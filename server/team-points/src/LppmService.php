<?php
declare(strict_types=1);
namespace P2K\TeamPoints;

/** Independent public leaderboard observations. Never writes canonical club points. */
final class LppmService {
    public const SOURCE='https://www.chess.com/leaderboard/clubs/matches';
    public const WINDOWS=['7d'=>7,'30d'=>30,'90d'=>90,'6m'=>184];
    private const INTERVAL=21600;
    private const LIMIT=800;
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
        if(!is_file($p))return ['snapshots'=>[$this->initial['official']],'last_attempt'=>null,'last_error'=>null];
        if(filesize($p)>24000000)throw new \RuntimeException('LPPM snapshot storage exceeds safe read budget');
        $s=json_decode((string)file_get_contents($p),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($s)||empty($s['snapshots'])||!is_array($s['snapshots']))throw new \RuntimeException('LPPM snapshot storage is invalid');
        return $s;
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
    private static function due(array $s,int $now): bool {
        $last=strtotime((string)end($s['snapshots'])['observed_at']);
        $attempt=strtotime((string)($s['last_attempt']??''));
        return $now-$last>=self::INTERVAL&&(!$attempt||$now-$attempt>=1800);
    }
    /** Called only by active-slot CLI maintenance. No public-request acquisition. */
    public function collect(float $deadline,?callable $fetch=null,?int $now=null): array {
        if(PHP_SAPI!=='cli'||PreviewIsolation::active())return ['status'=>'disabled'];
        $now=$now??time();$s=$this->state();
        if(!self::due($s,$now))return ['status'=>'not_due'];
        if($deadline-microtime(true)<2)return ['status'=>'budget'];
        if(!is_dir($this->dir)&&!@mkdir($this->dir,0700,true)&&!is_dir($this->dir))throw new \RuntimeException('LPPM directory unavailable');
        $lock=fopen($this->dir.'/collect.lock','c');
        if(!$lock)throw new \RuntimeException('LPPM lock unavailable');
        try {
            if(!flock($lock,LOCK_EX|LOCK_NB))return ['status'=>'busy'];
            $s=$this->state();if(!self::due($s,$now))return ['status'=>'not_due'];
            $s['last_attempt']=gmdate('c',$now);
            try {
                $rows=self::parsePage($fetch?$fetch():self::download($deadline));
                $old=array_column(end($s['snapshots'])['clubs'],null,'slug');
                foreach($rows as &$c)if($c['avatar']===''&&!empty($old[$c['slug']]['avatar']))$c['avatar']=self::avatar($old[$c['slug']]['avatar']);
                unset($c);
                $s['snapshots'][]=['observed_at'=>gmdate('c',$now),'clubs'=>$rows];
                $s['snapshots']=array_slice($s['snapshots'],-self::LIMIT);
                $s['last_error']=null;$this->write($s);
                return ['status'=>'collected','rows'=>50];
            }catch(\Throwable $e){
                $s['last_error']=substr($e->getMessage(),0,180);
                $this->write($s);return ['status'=>'failed','error'=>$s['last_error']];
            }
        }finally{flock($lock,LOCK_UN);fclose($lock);}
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
            if($rows&&!isset($missing[$slug])&&$seedEnd-($n-1)*86400>=$seedStart){
                $sum=0;foreach($rows as $d=>$v)if(strtotime($d.'T00:00:00Z')>=$seedEnd-($n-1)*86400)$sum+=$v;
                $rate=$sum/$n;$source='dma-seed';
            }
            $actual=$observed[$slug]??[];
            $recent=array_values(array_filter($actual,static fn($v)=>$v[0]>=$start-43200));
            $candidate=$recent[0]??null;
            if($candidate&&abs($candidate[0]-$start)<=43200&&count($recent)>=max(2,(int)floor($n*4*.75))){
                $valid=true;$prev=$candidate;
                foreach(array_slice($recent,1) as $v){if($v[0]-$prev[0]>43200||$v[1]<$prev[1]){$valid=false;break;}$prev=$v;}
                if($valid&&$prev[0]===$at&&$at>$candidate[0]){$rate=($prev[1]-$candidate[1])*86400/($at-$candidate[0]);$source='official';}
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
            $clubs[]=$c+['avatar'=>'']+['rate'=>$rate,'rate_source'=>$source,'reconstructed'=>$series,'observed'=>$actual];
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
        return ['ok'=>true,'window'=>$window,'days'=>$n,'observed_at'=>$current['observed_at'],'anchor'=>$at,'start'=>$start,'seed_to'=>$seed['to'],'stale'=>($now??time())-$at>43200,'last_attempt'=>$s['last_attempt'],'last_error'=>$s['last_error'],'snapshot_count'=>count($snaps),'snapshot_times'=>array_column($snaps,'observed_at'),'clubs'=>$clubs,'own'=>$own,'next'=>$next,'crossings'=>(object)$crossings,'known'=>count(array_filter($clubs,static fn($c)=>$c['rate']!==null))];
    }
}
