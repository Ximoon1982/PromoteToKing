<?php
declare(strict_types=1);
namespace P2K\TeamPoints\ClubReports;

use P2K\TeamPoints\PublicReadDatabase;
use PDO;

/** Recognition only: never rewrites historic games, match scores, or roster events. */
final class RecognitionPolicy {
    private array $excluded=[];
    private array $current=[];
    private array $aliases=[];
    private static ?self $loaded=null;
    public const SECTIONS=['daily','arena','tournaments','achievements','daily-promotions','live-promotions'];
    private static function key(mixed $v):string{return strtolower(trim((string)(is_array($v)?($v['username']??$v['name']??$v['username_key']??''):$v)));}
    public static function isFairPlay(string $status):bool{return preg_match('/fair[\s_-]*play/i',$status)===1;}
    public static function isClosed(string $status):bool{return preg_match('/^(?:closed|disabled)(?:$|[\s:_-])/i',trim($status))===1;}
    private function add(mixed $name):void{$k=self::key($name);if($k!=='')$this->excluded[$k]=true;}
    private function canonical(string $key):string{
        $seen=[];while(isset($this->aliases[$key])&&!isset($seen[$key])){$seen[$key]=true;$key=$this->aliases[$key];}return $key;
    }
    public static function fromEvidence(array $players,array $departures,array $mca,array $archive,array $aliases):self{
        $p=new self();
        foreach($aliases as $a){$k=self::key($a['username_key']??'');$c=self::key($a['canonical_username_key']??'');if($k!==''&&$c!==''&&$k!==$c&&!empty($a['trusted']))$p->aliases[$k]=$c;}
        $fair=[];
        foreach($players as $v){
            $k=self::key($v['username_key']??'');if($k==='')continue;
            $status=(string)($v['account_status']??'');
            if(!empty($v['current_member'])&&!self::isClosed($status)&&!self::isFairPlay($status))$p->current[$p->canonical($k)]=true;
            if(self::isFairPlay($status))$fair[$k]=true;
            elseif(self::isClosed($status))$p->add($k);
        }
        foreach($departures as $v){
            // A mere 404/410 departure can be an old username. Only explicit Fair Play
            // evidence from this historical event is propagated to a trusted identity.
            $m=json_decode((string)($v['metadata_json']??''),true);
            if(!is_array($m))continue;
            $status=(string)($m['profile_account_status']??'').' '.(string)($m['profile_closure_reason']??'');
            if(self::isFairPlay($status)){$k=self::key($v['username']??'');if($k!=='')$fair[$k]=true;}
        }
        foreach($mca as $v)if(($v['account_state']??'')==='closed_account')$p->add($v['username_key']??'');
        // Respect the global tournament archive exclusions exactly as BrowseIndex does.
        // Entries may be explicit Fair Play or another recorded medal exclusion reason.
        foreach($archive['excludedMedalists']??[] as $v){
            $p->add($v);$k=self::key($v);
            if($k!==''&&is_array($v)&&self::isFairPlay((string)($v['reason']??'')))$fair[$k]=true;
        }
        foreach($archive['tournaments']??[] as $t)foreach($t['fairPlayRemovals']??[] as $v){$k=self::key($v);if($k!=='')$fair[$k]=true;}
        // Propagate confirmed Fair Play across trusted aliases, not unverified renames.
        $canonical=[];foreach(array_keys($fair) as $k){$p->add($k);$canonical[$p->canonical($k)]=true;}
        foreach(array_keys($canonical) as $k)$p->add($k);
        foreach(array_keys($p->aliases) as $k)if(isset($canonical[$p->canonical($k)]))$p->add($k);
        return $p;
    }
    public static function load(string $club):self{
        if(self::$loaded!==null)return self::$loaded;
        $core=PublicReadDatabase::core();$analytics=PublicReadDatabase::analytics();
        $players=$core->query('SELECT username_key,account_status,current_member FROM p2k_g_players')->fetchAll(PDO::FETCH_ASSOC);
        $departures=$core->query("SELECT username,metadata_json FROM p2k_g_member_events WHERE event_type='left' AND profile_status='closed' AND metadata_json IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        $aliases=$core->query('SELECT username_key,canonical_username_key,trusted FROM p2k_g_identity_map WHERE trusted=1 AND username_key<>canonical_username_key')->fetchAll(PDO::FETCH_ASSOC);
        $q=$analytics->prepare("SELECT username_key,account_state FROM p2k_lr_players WHERE club_slug=? AND account_state='closed_account'");$q->execute([$club]);$mca=$q->fetchAll(PDO::FETCH_ASSOC);
        require_once dirname(__DIR__,3).'/tournaments/src/bootstrap.php';
        $archive=(new \P2K\Tournaments\TournamentService())->archive();
        return self::$loaded=self::fromEvidence($players,$departures,$mca,$archive,$aliases);
    }
    public function canonicalUsername(string $name):string{return $this->canonical(self::key($name));}
    public function allows(mixed $name,bool $currentOnly=false):bool{
        $k=self::key($name);if($k===''||isset($this->excluded[$k]))return false;
        return !$currentOnly||isset($this->current[$this->canonical($k)]);
    }
    public function medalists(array $raw):array{
        $out=[];foreach($raw as $v){$k=self::key($v);if(!$this->allows($v)||isset($out[$k]))continue;$out[$k]=trim((string)(is_array($v)?($v['username']??$v['name']??''):$v));}
        return array_values($out);
    }
    public function fingerprint(string $section,string $eligibility):string{
        $excluded=array_keys($this->excluded);sort($excluded,SORT_STRING);
        $current=$section!=='tournaments'&&$eligibility==='current'?array_keys($this->current):[];sort($current,SORT_STRING);
        $aliases=$this->aliases;ksort($aliases,SORT_STRING);
        return hash('sha256',json_encode(['recognition-v1',$excluded,$current,$aliases],JSON_THROW_ON_ERROR));
    }
    /** Invalidate old or changed eligibility projections without modifying saved data. */
    public static function publicationView(array $report,string $club):array{
        $keys=array_filter(self::SECTIONS,static fn($k)=>isset($report['sections'][$k]['data'])&&is_array($report['sections'][$k]['data']));
        if(!$keys)return $report;
        try{$policy=self::load($club);}catch(\Throwable $e){error_log('CRG recognition policy: '.$e->getMessage());$policy=null;}
        foreach($keys as $key){
            $s=&$report['sections'][$key];
            $hash=$policy?->fingerprint($key,(string)$report['eligibility']);
            if($hash===null||!is_string($s['data']['recognition_policy']??null)||!hash_equals($hash,$s['data']['recognition_policy'])){
                $s['data']=null;$s['state']=$policy===null?'failed':'pending';
                $s['error']=$policy===null?'Eligibility sources unavailable. Recognition data withheld; retry.':'Eligibility needs refreshing. Regenerate this section before publication.';
            }unset($s);
        }
        return $report;
    }
}
