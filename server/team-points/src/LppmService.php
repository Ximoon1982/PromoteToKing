<?php
declare(strict_types=1);
namespace P2K\TeamPoints;

/** Independent public leaderboard observations. Never writes canonical club points. */
final class LppmService {
    public const SOURCE='https://www.chess.com/leaderboard/clubs/matches';
    public const WINDOWS=['7d'=>7,'30d'=>30,'90d'=>90,'6m'=>184];
    private const INTERVAL=21600;
    private const LIMIT=800;
    private const RETRY=1800;
    private string $dir;
    private array $initial;
    public function __construct(array $config, ?string $dir=null, ?array $initial=null) {
        $runtime=rtrim((string)($config['storage']['runtime_dir']??''),'/\\');
        $this->dir=$dir??(($runtime!==''?$runtime:dirname(__DIR__,3).'/data/runtime-v280').'/lppm');
        $this->initial=$initial??json_decode((string)file_get_contents(dirname(__DIR__).'/resources/lppm-seed.json'),true,512,JSON_THROW_ON_ERROR);
    }
    private static function avatar(string $url): string {
        if(strlen($url)>1000)return '';
        if(str_starts_with($url,'//'))$url='https:'.$url;
        $p=parse_url($url);
        return is_array($p)&&($p['scheme']??'')==='https'&&in_array(strtolower($p['host']??''),['images.chesscomfiles.com','www.chess.com','chess.com'],true)&&!isset($p['user'])&&!isset($p['port'])&&!isset($p['pass'])?$url:'';
    }
    public static function parsePage(string $html): array {
        if(strlen($html)>4000000)throw new \RuntimeException('Leaderboard response too large');
        $dom=new \DOMDocument();
        if(!@$dom->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))throw new \RuntimeException('Invalid leaderboard HTML');
        $xp=new \DOMXPath($dom);$rows=[];
        $number='([0-9][0-9,]*)';$percent='[0-9]+(?:\.[0-9]+)?\s*%';
        $pattern='/^\s*#?\s*(\d{1,3})\s+(.+?)\s+'.$number.'\s*'.$percent.'\s+'.$number.'\s*'.$percent.'\s+'.$number.'\s*'.$percent.'\s+'.$percent.'\s+'.$number.'\s*$/u';
        foreach($xp->query('//a[@href]') as $a){
            if(!preg_match('~^(?:https://www\.chess\.com)?/club/([a-z0-9_-]+)(?:/)?(?:[?#].*)?$~iD',trim($a->getAttribute('href')),$m))continue;
            $slug=strtolower($m[1]);$node=$a;
            for($depth=0;$depth<6 && $node instanceof \DOMElement;$depth++,$node=$node->parentNode){
                $text=[];foreach($xp->query('.//text()[not(ancestor::script) and not(ancestor::style)]',$node) as $t){$s=trim($t->nodeValue);if($s!=='')$text[]=$s;}
                $s=preg_replace('/[\s\x{00a0}\x{202f}]+/u',' ',implode(' ',$text));
                if(!preg_match($pattern,(string)$s,$parts))continue;
                $rank=(int)$parts[1];if($rank<1||$rank>50)continue;
                $v=['rank'=>$rank,'slug'=>$slug,'name'=>trim($parts[2])];
                foreach(['wins'=>3,'draws'=>4,'losses'=>5,'points'=>6] as $k=>$i)$v[$k]=(int)str_replace(',','',$parts[$i]);
                if(isset($rows[$slug])&&array_diff_assoc($v,$rows[$slug]))throw new \RuntimeException('Conflicting leaderboard rows');
                $avatar=$rows[$slug]['avatar']??'';
                if($avatar==='')foreach($xp->query('.//img',$node) as $img){
                    foreach(['data-src','src'] as $attr){$url=self::avatar($img->getAttribute($attr));if($url!==''){$avatar=$url;break 2;}}
                }
                $rows[$slug]=$v+['avatar'=>$avatar];break;
            }
        }
        $ranks=array_column($rows,'rank');sort($ranks);
        if(count($rows)!==50||$ranks!==range(1,50)||!isset($rows['promote-to-king']))throw new \RuntimeException('Incomplete leaderboard or layout changed');
        usort($rows,static fn($a,$b)=>$a['rank']<=>$b['rank']);
        return array_values($rows);
    }
    private static function download(float $deadline): string {
        $ms=(int)floor(min(6,max(0,$deadline-microtime(true)))*1000);
        if($ms<1000)throw new \RuntimeException('Insufficient collection budget');
        $ch=curl_init(self::SOURCE);$body='';
        curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT_MS=>min(2000,$ms),CURLOPT_TIMEOUT_MS=>$ms,CURLOPT_USERAGENT=>'Mozilla/5.0 (compatible; P2K LPPM; +https://www.promotetoking.org/)',CURLOPT_HTTPHEADER=>['Accept: text/html','Accept-Language: en-US,en;q=0.9'],CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body): int{if(strlen($body)+strlen($chunk)>4000000)return 0;$body.=$chunk;return strlen($chunk);}]);
        $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
        if($ok===false||$status!==200)throw new \RuntimeException('Leaderboard HTTP '.$status.' or transport error');
        return $body;
    }
    private function state(): array {
        $p=$this->dir.'/observations.json';
        if(!is_file($p))return ['snapshots'=>[$this->initial['official']],'last_attempt'=>null,'last_error'=>null,'consecutive_failures'=>0,'pending_refresh_at'=>null];
        if(filesize($p)>24000000)throw new \RuntimeException('LPPM snapshot storage exceeds safe read budget');
        $s=json_decode((string)file_get_contents($p),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($s)||empty($s['snapshots'])||!is_array($s['snapshots']))throw new \RuntimeException('LPPM snapshot storage is invalid');
        // Upgrade existing production state in memory, without changing its samples.
        return $s+['consecutive_failures'=>empty($s['last_error'])?0:1,'pending_refresh_at'=>null,'last_attempt_source'=>empty($s['last_attempt'])?null:'cron','attempt_in_progress'=>false,'last_success_source'=>null];
    }
    private function write(array $s): void {
        $tmp=tempnam($this->dir,'.lppm-');
        if($tmp===false)throw new \RuntimeException('LPPM temp file unavailable');
        try {
            if(file_put_contents($tmp,json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE))===false)throw new \RuntimeException('LPPM snapshot write failed');
            chmod($tmp,0640);
            if(!rename($tmp,$this->dir.'/observations.json'))throw new \RuntimeException('LPPM snapshot commit failed');
        } finally {if(is_file($tmp))unlink($tmp);}
    }
    private static function nextEligible(array $s): int {
        $last=strtotime((string)end($s['snapshots'])['observed_at']);
        $attempt=strtotime((string)($s['last_attempt']??''))?:0;
        $pending=!empty($s['pending_refresh_at']);
        return max($pending?strtotime((string)$s['pending_refresh_at']):$last+self::INTERVAL,$attempt+self::RETRY);
    }
    private static function due(array $s,int $now): bool {
        return $now>=self::nextEligible($s);
    }
    private function lock() {
        if(!is_dir($this->dir)&&!@mkdir($this->dir,0700,true)&&!is_dir($this->dir))throw new \RuntimeException('LPPM directory unavailable');
        $lock=fopen($this->dir.'/collect.lock','c');
        if(!$lock)throw new \RuntimeException('LPPM lock unavailable');
        return $lock;
    }
    private function describe(array $s,int $now): array {
        $snaps=$s['snapshots'];$latest=end($snaps);
        $at=strtotime($latest['observed_at']);$initial=strtotime($this->initial['official']['observed_at']);
        $attempt=strtotime((string)($s['last_attempt']??''))?:0;
        $next=self::nextEligible($s);
        $production=$at>$initial;
        $interrupted=!empty($s['attempt_in_progress'])&&$now-$attempt>60;
        $failures=(int)($s['consecutive_failures']??0)+($interrupted?1:0);
        $error=$interrupted?'Previous acquisition did not complete':($s['last_error']??null);
        if($error&&!preg_match('/^(Leaderboard HTTP [0-9]+ or transport error|Incomplete leaderboard or layout changed|Invalid leaderboard HTML|Leaderboard response too large|Conflicting leaderboard rows|Insufficient collection budget|Previous acquisition did not complete)$/D',(string)$error))$error='Acquisition or persistence failed';
        $pending=$s['pending_refresh_at']??null;
        $status=$error?'failed':($pending?'queued':(!$production?'awaiting_first_sample':($now>$next+1800?'overdue':($now>=$next?'due':'healthy'))));
        if(!empty($s['attempt_in_progress'])&&!$interrupted)$status='running';
        $counts=array_fill_keys(array_keys(self::WINDOWS),0);$bins=array_fill_keys(array_keys(self::WINDOWS),[]);
        foreach($snaps as $snap){
            $t=strtotime($snap['observed_at']);
            foreach(self::WINDOWS as $key=>$days)if($t>$initial&&$t>$at-$days*86400){
                $counts[$key]++;$bins[$key][(int)floor(($at-$t)/self::INTERVAL)]=true;
            }
        }
        $coverage=[];foreach(self::WINDOWS as $key=>$days)$coverage[$key]=['samples'=>$counts[$key],'covered_slots'=>count($bins[$key]),'expected'=>$days*4,'percent'=>min(100,round(100*count($bins[$key])/($days*4),1))];
        return ['status'=>$status,'interval_seconds'=>self::INTERVAL,'retry_seconds'=>self::RETRY,
          'last_attempt'=>$s['last_attempt']??null,'last_attempt_source'=>$s['last_attempt_source']??null,
          'last_success'=>$production?$latest['observed_at']:null,'last_success_source'=>$production?($s['last_success_source']??'cron'):null,
          'last_observation'=>$latest['observed_at'],'next_due'=>gmdate('c',$next),'pending_refresh_at'=>$pending,
          'consecutive_failures'=>$failures,'last_error'=>$error,'snapshot_count'=>count($snaps),
          'production_samples'=>count(array_filter($snaps,static fn($v)=>strtotime($v['observed_at'])>$initial)),
          'rows'=>count($latest['clubs']),'coverage'=>$coverage];
    }
    public function health(?int $now=null): array {return $this->describe($this->state(),$now??time());}
    /** Authenticated browser action only queues a bounded maintenance request. */
    public function requestRefresh(?int $now=null): array {
        if(PreviewIsolation::active())throw new \RuntimeException('Preview is read-only');
        $now=$now??time();$lock=$this->lock();
        try {
            if(!flock($lock,LOCK_EX|LOCK_NB))return ['status'=>'busy','health'=>$this->health($now)];
            $s=$this->state();
            if(!empty($s['pending_refresh_at']))return ['status'=>'already_queued','health'=>$this->describe($s,$now)];
            $s['pending_refresh_at']=gmdate('c',$now);
            $this->write($s);
            return ['status'=>'queued','health'=>$this->describe($s,$now)];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    /** Called only by active-slot CLI maintenance. No public-request acquisition. */
    public function collect(float $deadline,?callable $fetch=null,?int $now=null): array {
        if(PHP_SAPI!=='cli'||PreviewIsolation::active())return ['status'=>'disabled'];
        $now=$now??time();$s=$this->state();
        if(!self::due($s,$now))return ['status'=>'not_due'];
        if($deadline-microtime(true)<2)return ['status'=>'budget'];
        $lock=$this->lock();
        try {
            if(!flock($lock,LOCK_EX|LOCK_NB))return ['status'=>'busy'];
            $s=$this->state();if(!self::due($s,$now))return ['status'=>'not_due'];
            $source=!empty($s['pending_refresh_at'])?'manual':'cron';
            if(!empty($s['attempt_in_progress']))$s['consecutive_failures']=(int)($s['consecutive_failures']??0)+1;
            // Persist attempt before network I/O, including the cooldown in case a worker dies.
            $s['last_attempt']=gmdate('c',$now);
            $s['last_attempt_source']=$source;$s['attempt_in_progress']=true;
            $this->write($s);
            try {
                $rows=self::parsePage($fetch?$fetch():self::download($deadline));
                $old=array_column(end($s['snapshots'])['clubs'],null,'slug');
                foreach($rows as &$c)if($c['avatar']===''&&!empty($old[$c['slug']]['avatar']))$c['avatar']=self::avatar($old[$c['slug']]['avatar']);
                unset($c);
                $s['snapshots'][]=['observed_at'=>gmdate('c',$now),'clubs'=>$rows,'origin'=>$source];
                $s['snapshots']=array_slice($s['snapshots'],-self::LIMIT);
                $s['last_error']=null;$s['consecutive_failures']=0;$s['pending_refresh_at']=null;
                $s['attempt_in_progress']=false;$s['last_success_source']=$source;
                $this->write($s);
                return ['status'=>'collected','rows'=>50,'source'=>$source];
            }catch(\Throwable $e){
                // If writing the new sample failed, reload the last committed state;
                // do not accidentally publish a failed acquisition on the error path.
                $s=$this->state();
                $s['last_error']=substr($e->getMessage(),0,180);
                $s['consecutive_failures']=(int)($s['consecutive_failures']??0)+1;
                $s['attempt_in_progress']=false;
                // Manual requests remain pending for the normal 30-minute retry.
                $this->write($s);return ['status'=>'failed','error'=>$s['last_error']];
            }
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    /** Seed bins are aligned to the original observation for the hybrid rate;
     * fractional boundary bins are weighted proportionally.
     * This is an estimate, never a new official historical observation. */
    private static function seedGain(array $rows,int $seedEnd,float $days): float {
        $sum=0.0;$whole=(int)floor($days);
        for($i=0;$i<$whole;$i++)$sum+=(float)($rows[gmdate('Y-m-d',$seedEnd-$i*86400)]??0);
        if($days>$whole)$sum+=($days-$whole)*(float)($rows[gmdate('Y-m-d',$seedEnd-$whole*86400)]??0);
        return $sum;
    }
    /** Exact same data/projection output for admin and public widget.
     * DMA-derived daily growth is provisional until a complete official observation
     * window is available. Negative corrections or discontinuous coverage reject
     * an official slope instead of manufacturing a trend. */
    public function model(string $window='90d',?int $now=null): array {
        if(!isset(self::WINDOWS[$window]))throw new \InvalidArgumentException('Invalid LPPM trend window');
        $n=self::WINDOWS[$window];$s=$this->state();$snaps=$s['snapshots'];$current=end($snaps);
        $at=strtotime($current['observed_at']);$anchor=strtotime($this->initial['official']['observed_at']);$seed=$this->initial['seed'];
        $seedEnd=strtotime($seed['to'].'T00:00:00Z');$seedStart=strtotime($seed['from'].'T00:00:00Z');
        $start=$at-$n*86400;
        $seedBy=[];foreach($seed['rows'] as $r)$seedBy[$r[1]][$r[0]]=(float)$r[2];
        $missing=array_fill_keys($seed['missing_or_zero_history']??[],true);
        $initialBy=array_column($this->initial['official']['clubs'],null,'slug');
        $observed=[];
        foreach($snaps as $snap){$t=strtotime($snap['observed_at']);foreach($snap['clubs'] as $c)$observed[$c['slug']][]=[$t,(float)$c['points']];}
        $clubs=[];
        foreach($current['clubs'] as $c){
            $c['avatar']=self::avatar((string)($c['avatar']??''));$slug=$c['slug'];$rate=null;$source='unknown';$series=[];$rows=$seedBy[$slug]??[];
            $hasSeed=$rows&&!isset($missing[$slug])&&isset($initialBy[$slug])&&$seedEnd-($n-1)*86400>=$seedStart;
            $actual=$observed[$slug]??[];
            // Find the latest uninterrupted, non-decreasing observation suffix.
            // A one-time probe-to-production gap of up to 24h is allowed for
            // initialization only. Later gaps over 12h or negative deltas break coverage.
            $suffix=[];
            foreach($actual as $v){
                $prev=$suffix?end($suffix):null;
                $limit=$prev&&$prev[0]===$anchor?86400:43200;
                if($prev&&($v[0]<=$prev[0]||$v[0]-$prev[0]>$limit||$v[1]<$prev[1]))$suffix=[];
                $suffix[]=$v;
            }
            $first=$suffix[0]??null;$last=$suffix?end($suffix):null;
            $observedDays=0.0;$seedDays=0.0;$reason='insufficient_contiguous_history';
            if($first&&$last&&$last[0]===$at)$observedDays=min((float)$n,max(0,($at-$first[0])/86400));
            // Official coverage uses the true elapsed time. Interpolate only
            // a bracketed boundary within the validated uninterrupted suffix.
            if($first&&$last&&$last[0]===$at&&$first[0]<=$start&&$last[0]>$start){
                $boundary=null;
                for($i=0;$i<count($suffix);$i++){
                    $v=$suffix[$i];
                    if($v[0]===$start){$boundary=$v[1];break;}
                    if($v[0]>$start&&$i>0){$p=$suffix[$i-1];$boundary=$p[1]+($v[1]-$p[1])*($start-$p[0])/($v[0]-$p[0]);break;}
                }
                if($boundary!==null){$rate=($last[1]-$boundary)/$n;$source='official';$observedDays=(float)$n;$reason='complete_official_window';}
            }
            if($rate===null&&$hasSeed&&$start<$anchor&&$first&&$first[0]===$anchor&&$last&&$last[0]===$at){
                $seedDays=min((float)$n,max(0,($anchor-$start)/86400));
                $gain=self::seedGain($rows,$seedEnd,$seedDays)+($last[1]-$first[1]);
                $rate=$gain/$n;
                $source=$at===$anchor?'dma-seed':'hybrid';
                $reason=$at===$anchor?'initial_seed':'rolling_seed_and_official';
            }
            // An unqualified gap/correction never becomes zero growth or a
            // fabricated hybrid. Retain the original provisional rate only
            // while some of that seed window still overlaps the requested period.
            if($rate===null&&$hasSeed&&$start<$anchor){
                $rate=self::seedGain($rows,$seedEnd,(float)$n)/$n;
                $source='dma-seed-fallback';$seedDays=0.0;$reason='unqualified_gap_or_correction';
            }
            // Reconstruct from the original official anchor only. Do not bridge
            // observation gaps with invented data or label reconstructed values as actual.
            if(isset($initialBy[$slug])&&$rows&&!isset($missing[$slug])&&$start<$anchor){
                $v=(float)$initialBy[$slug]['points'];
                $rev=[[$anchor,$v]];
                for($d=$seedEnd;$d>=$seedStart&&$d>=($start-86400);$d-=86400){$v-=($rows[gmdate('Y-m-d',$d)]??0);$rev[]=[$d,$v];}
                $series=array_values(array_filter(array_reverse($rev),static fn($p)=>$p[0]>=$start&&$p[1]>=0));
            }
            $actual=array_values(array_filter($actual,static fn($p)=>$p[0]>=$start));
            $clubs[]=$c+['avatar'=>'']+['rate'=>$rate,'rate_source'=>$source,'rate_coverage'=>['official_days'=>round($observedDays,3),'seed_days'=>round($seedDays,3),'reason'=>$reason],'reconstructed'=>$series,'observed'=>$actual];
        }
        $own=null;foreach($clubs as $c)if($c['slug']==='promote-to-king')$own=$c;
        $next=null;$crossings=[];
        if($own&&$own['rate']!==null)foreach($clubs as $c){
            if($c['slug']===$own['slug']||$c['rate']===null||$c['points']<=$own['points']||$c['rate']>=$own['rate'])continue;
            $days=($c['points']-$own['points'])/($own['rate']-$c['rate']);
            if($days<=0||$days>1825)continue;
            $cross=['slug'=>$c['slug'],'name'=>$c['name'],'rank'=>$c['rank'],'days'=>$days,'at'=>$at+(int)round($days*86400),'points'=>$own['points']+$own['rate']*$days];
            $crossings[$c['slug']]=$cross;if($next===null||$cross['days']<$next['days'])$next=$cross;
        }
        return ['ok'=>true,'window'=>$window,'days'=>$n,'observed_at'=>$current['observed_at'],'anchor'=>$at,'start'=>$start,'seed_to'=>$seed['to'],'stale'=>($now??time())-$at>43200,'last_attempt'=>$s['last_attempt'],'last_error'=>$this->describe($s,$now??time())['last_error'],'health'=>$this->describe($s,$now??time()),'snapshot_count'=>count($snaps),'snapshot_times'=>array_column($snaps,'observed_at'),'clubs'=>$clubs,'own'=>$own,'next'=>$next,'crossings'=>(object)$crossings,'known'=>count(array_filter($clubs,static fn($c)=>$c['rate']!==null))];
    }
}
