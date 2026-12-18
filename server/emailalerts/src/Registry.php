<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;

use PDO;
use RuntimeException;
use InvalidArgumentException;
use DateTimeZone;

/** PRA-A. No mail transport, verification or scheduler is present in this increment. */
final class Registry
{
    public const CLUB='promote-to-king';
    public const CONTROLS=[1,2,3,4,5,7,10,14];
    public const CONSENT_VERSION='pra-a-1';
    private PDO $db;
    private string $key;
    private function __construct(PDO $db,string $key){$this->db=$db;$this->key=$key;}
    public static function privateRoot(string $webRoot):string
    {
        $root=realpath($webRoot);
        if($root===false||!is_dir($root))throw new RuntimeException('Web root unavailable.');
        return dirname($root).'/.p2k-emailalerts-'.substr(hash('sha256',$root),0,12);
    }
    /** Optional priority hints for the existing active CLI Green worker.
     * Read only stable IDs, never addresses, keys or consent content. No migration. */
    public static function membershipRefreshPriorityIds(string $webRoot):array
    {
        try{
            $root=self::privateRoot($webRoot);
            foreach([$root,$root.'/registry'] as $dir)if(is_link($dir)||!is_dir($dir)||(fileperms($dir)&0777)!==0700)return [];
            $path=$root.'/registry/subscriptions.sqlite';self::secureFile($path);
            if(!defined('PDO::SQLITE_ATTR_OPEN_FLAGS')||!defined('PDO::SQLITE_OPEN_READONLY'))return [];
            $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
            $db->exec('PRAGMA query_only=ON; PRAGMA busy_timeout=100');
            $q=$db->prepare("SELECT player_id FROM subscriptions WHERE club=? AND status='active' AND onboarding=0 AND player_id IS NOT NULL ORDER BY username LIMIT 1000");
            $q->execute([self::CLUB]);return array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN));
        }catch(\Throwable){return [];}
    }
    private static function supported():void
    {
        if(!extension_loaded('pdo_sqlite')||!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt'))
            throw new RuntimeException('PDO SQLite and Sodium are required.');
    }
    private static function secureDirectory(string $path):void
    {
        if(is_link($path))throw new RuntimeException('Unsafe storage directory.');
        if(!is_dir($path)&&!@mkdir($path,0700)&&!is_dir($path))throw new RuntimeException('Private storage cannot be created.');
        clearstatcache(true,$path);
        if(is_link($path)||!is_dir($path)||((fileperms($path)&0777)!==0700))throw new RuntimeException('Private storage permissions must be 0700.');
    }
    private static function secureFile(string $path):void
    {
        clearstatcache(true,$path);
        if(is_link($path)||!is_file($path)||((fileperms($path)&0777)!==0600))throw new RuntimeException('Private file permissions must be 0600.');
    }
    public static function diagnostics(string $webRoot):array
    {
        $out=['sqlite'=>extension_loaded('pdo_sqlite'),'sodium'=>function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt'),'storage_ready'=>false,'enrollment_enabled'=>false,'delivery_enabled'=>false];
        try{
            $root=self::privateRoot($webRoot);
            $out['outside_root_parent_writable']=is_writable(dirname($root));
            if(!is_dir($root))return $out;
            $s=self::open($webRoot);
            $out['storage_ready']=true;$out['enrollment_enabled']=$s->enrollmentEnabled();
            if($s->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pra_sender_modes'")->fetchColumn()!==false)
                $out['delivery_enabled']=(bool)$s->db->query("SELECT 1 FROM pra_sender_modes m JOIN pra_sender_controls c ON c.kind=m.kind AND c.epoch=m.epoch WHERE m.mode<>'paused' LIMIT 1")->fetchColumn();
            elseif($s->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pra_sender_controls'")->fetchColumn()!==false)
                $out['delivery_enabled']=(bool)$s->db->query('SELECT 1 FROM pra_sender_controls WHERE enabled=1 LIMIT 1')->fetchColumn();
        }catch(\Throwable){$out['storage_error']=true;}
        return $out;
    }
    public static function initialize(string $webRoot):self
    {
        self::supported();
        $root=self::privateRoot($webRoot);
        $old=umask(0077);
        try{
            self::secureDirectory($root);
            self::secureDirectory($root.'/keys');self::secureDirectory($root.'/registry');
            $lockPath=$root.'/setup.lock';
            if(is_link($lockPath))throw new RuntimeException('Unsafe setup lock.');
            $lock=fopen($lockPath,'c+b');
            if(!$lock)throw new RuntimeException('Setup lock unavailable.');
            try{
                if(!flock($lock,LOCK_EX))throw new RuntimeException('Setup lock unavailable.');
                $kp=$root.'/keys/email-v1.key';$dp=$root.'/registry/subscriptions.sqlite';
                if(file_exists($dp)&&!is_file($kp))throw new RuntimeException('Existing registry requires its original key.');
                if(!file_exists($kp)){
                    $f=@fopen($kp,'xb');
                    if(!$f)throw new RuntimeException('Unable to generate encryption key.');
                    try{if(fwrite($f,random_bytes(32))!==32||!fflush($f))throw new RuntimeException('Unable to persist encryption key.');}
                    finally{fclose($f);}
                }
                self::secureFile($kp);
                $key=file_get_contents($kp);
                if(!is_string($key)||strlen($key)!==32)throw new RuntimeException('Invalid encryption key.');
                if(!file_exists($dp)){
                    $f=@fopen($dp,'xb');if(!$f)throw new RuntimeException('Unable to create registry.');fclose($f);
                }
                self::secureFile($dp);
                $db=self::connect($dp);
                $db->exec("CREATE TABLE IF NOT EXISTS settings (club TEXT PRIMARY KEY,enrollment INTEGER NOT NULL DEFAULT 0);
                    CREATE TABLE IF NOT EXISTS subscriptions (club TEXT NOT NULL,username TEXT NOT NULL,status TEXT NOT NULL,
                    email_cipher TEXT,preferences TEXT NOT NULL,consent_version TEXT,consented_at TEXT,created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,revision INTEGER NOT NULL,PRIMARY KEY(club,username));
                    CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY AUTOINCREMENT,club TEXT NOT NULL,username TEXT NOT NULL,
                    at TEXT NOT NULL,kind TEXT NOT NULL,actor TEXT NOT NULL,before_json TEXT,after_json TEXT);
                    CREATE INDEX IF NOT EXISTS events_user ON events(club,username,id DESC);
                    CREATE INDEX IF NOT EXISTS subscriptions_status ON subscriptions(club,status,username);");
                $q=$db->prepare('INSERT OR IGNORE INTO settings(club,enrollment) VALUES (?,0)');$q->execute([self::CLUB]);
                $s=new self($db,$key);$s->upgrade();return $s;
            }finally{flock($lock,LOCK_UN);fclose($lock);}
        }finally{umask($old);}
    }
    private static function connect(string $path):PDO
    {
        $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout=2500; PRAGMA foreign_keys=ON; PRAGMA secure_delete=ON;');
        return $db;
    }
    public static function open(string $webRoot):self
    {
        self::supported();$root=self::privateRoot($webRoot);
        foreach([$root,$root.'/keys',$root.'/registry'] as $dir){
            if(is_link($dir)||!is_dir($dir)||(fileperms($dir)&0777)!==0700)throw new RuntimeException('Private registry not initialized.');
        }
        $kp=$root.'/keys/email-v1.key';$dp=$root.'/registry/subscriptions.sqlite';
        self::secureFile($kp);self::secureFile($dp);
        $key=file_get_contents($kp);if(!is_string($key)||strlen($key)!==32)throw new RuntimeException('Invalid encryption key.');
        $s=new self(self::connect($dp),$key);$s->upgrade();return $s;
    }
    private function upgrade():void
    {
        $columns=fn()=>array_column($this->db->query('PRAGMA table_info(subscriptions)')->fetchAll(),'name');
        $c=$columns();if(in_array('player_id',$c,true)&&in_array('onboarding',$c,true)&&in_array('schedule_after',$c,true))return;
        $this->write(function()use($columns){
            $c=$columns();
            if(!in_array('player_id',$c,true))$this->db->exec('ALTER TABLE subscriptions ADD COLUMN player_id TEXT; ALTER TABLE subscriptions ADD COLUMN display_username TEXT; ALTER TABLE subscriptions ADD COLUMN resume_status TEXT; CREATE UNIQUE INDEX subscriptions_identity ON subscriptions(club,player_id) WHERE player_id IS NOT NULL');
            if(!in_array('schedule_after',$c,true))$this->db->exec('ALTER TABLE subscriptions ADD COLUMN schedule_after INTEGER NOT NULL DEFAULT 0');
            if(!in_array('onboarding',$c,true)){
                // 0 = configured (legacy active preserved), 1 = must configure after
                // verification, 2 = migrated pending subscription awaiting initial queue check.
                $this->db->exec("ALTER TABLE subscriptions ADD COLUMN onboarding INTEGER NOT NULL DEFAULT 0;
                    UPDATE subscriptions SET onboarding=2 WHERE status='pending_verification' OR (status='suspended_membership' AND resume_status='pending_verification')");
            }
        });
    }
    public static function playerKey(string $id):string
    {
        if(!preg_match('/^[1-9][0-9]{0,19}$/D',$id))throw new InvalidArgumentException('Confirmed player ID required.');
        return '@pid:'.$id;
    }
    private static function recordKey(string $key):string
    {
        return str_starts_with($key,'@pid:')?self::playerKey(substr($key,5)):self::username($key);
    }
    /** Stable identity transfer; never assign an old address without historical evidence. */
    public function bind(array $identity):string
    {
        $key=self::playerKey($identity['player_id']);$name=self::username($identity['username']);
        return $this->write(function()use($identity,$key,$name){
            $old=$this->own($key);
            if($old){
                if($old['username']!==$name){
                    $q=$this->db->prepare('UPDATE subscriptions SET display_username=?,updated_at=?,revision=revision+1 WHERE club=? AND username=?');
                    $q->execute([$name,gmdate(DATE_ATOM),self::CLUB,$key]);
                    $this->event($key,'username_changed','green_identity',$old,$this->own($key));
                }
                return $key;
            }
            $candidates=[];
            foreach($identity['aliases'] as $alias=>$observed){
                $alias=self::username((string)$alias);$row=$this->own($alias);
                if(!$row)continue;
                $consent=strtotime((string)$row['consented_at']);
                if(!$observed||!$consent||$observed>$consent)throw new InvalidArgumentException('A previous subscription needs identity review before it can be transferred.');
                $candidates[$alias]=$row;
            }
            if(count($candidates)>1)throw new InvalidArgumentException('Multiple historical subscriptions need identity review.');
            if(!$candidates)return $key;
            $legacy=array_key_first($candidates);$before=$candidates[$legacy];
            $q=$this->db->prepare('SELECT email_cipher FROM subscriptions WHERE club=? AND username=? AND player_id IS NULL');
            $q->execute([self::CLUB,$legacy]);$cipher=$q->fetchColumn();
            if($cipher===false)throw new RuntimeException('Legacy identity changed.');
            $replacement=null;
            if($cipher!==null){
                if(!is_string($cipher)||!str_starts_with($cipher,'v1:'))throw new RuntimeException('Legacy cipher format invalid.');
                $bytes=base64_decode(substr($cipher,3),true);
                if($bytes===false||strlen($bytes)<40)throw new RuntimeException('Legacy cipher invalid.');
                $plain=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes,24),self::CLUB."\0".$legacy."\0v1",substr($bytes,0,24),$this->key);
                if($plain===false)throw new RuntimeException('Legacy cipher authentication failed.');
                try{$replacement=$this->seal($key,$plain);}finally{sodium_memzero($plain);}
            }
            $q=$this->db->prepare('UPDATE subscriptions SET username=?,player_id=?,display_username=?,email_cipher=?,updated_at=?,revision=revision+1 WHERE club=? AND username=? AND player_id IS NULL');
            $q->execute([$key,$identity['player_id'],$name,$replacement,gmdate(DATE_ATOM),self::CLUB,$legacy]);
            if($q->rowCount()!==1)throw new RuntimeException('Identity migration did not complete.');
            $q=$this->db->prepare('UPDATE events SET username=? WHERE club=? AND username=?');$q->execute([$key,self::CLUB,$legacy]);
            $this->event($key,'player_id_bound','green_identity',$before,$this->own($key));
            return $key;
        });
    }
    public function membership(string $key,bool $current):void
    {
        $key=self::recordKey($key);
        $this->write(function()use($key,$current){
            $old=$this->own($key);
            if(!$old||$old['player_id']===null||$old['status']==='unsubscribed')return;
            if(!$current&&in_array($old['status'],['pending_verification','active','verified_unconfigured','paused'],true)){
                $q=$this->db->prepare("UPDATE subscriptions SET resume_status=status,status='suspended_membership',updated_at=?,revision=revision+1 WHERE club=? AND username=?");
                $q->execute([gmdate(DATE_ATOM),self::CLUB,$key]);$this->event($key,'membership_suspended','green_roster',$old,$this->own($key));
            }elseif($current&&$old['status']==='suspended_membership'){
                $q=$this->db->prepare("UPDATE subscriptions SET status=CASE WHEN resume_status IN ('active','verified_unconfigured','paused') THEN resume_status ELSE 'pending_verification' END,resume_status=NULL,updated_at=?,revision=revision+1 WHERE club=? AND username=?");
                $q->execute([gmdate(DATE_ATOM),self::CLUB,$key]);$this->event($key,'membership_restored','green_roster',$old,$this->own($key));
            }
        });
    }
    private function write(callable $fn):mixed
    {
        $old=umask(0077);
        try{
            $this->db->exec('BEGIN IMMEDIATE');
            try{$out=$fn();$this->db->exec('COMMIT');return $out;}
            catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
        }finally{umask($old);}
    }
    public function enrollmentEnabled():bool
    {
        $q=$this->db->prepare('SELECT enrollment FROM settings WHERE club=?');$q->execute([self::CLUB]);
        $v=$q->fetchColumn();if($v===false)throw new RuntimeException('Registry not initialized.');return (int)$v===1;
    }
    public function setEnrollment(bool $enabled,string $actor):void
    {
        $actor=self::username($actor);
        $this->write(function()use($enabled,$actor){
            $before=$this->enrollmentEnabled();
            if($before===$enabled)return;
            $q=$this->db->prepare('UPDATE settings SET enrollment=? WHERE club=?');$q->execute([(int)$enabled,self::CLUB]);
            $this->event('@settings','enrollment_changed',$actor,['enabled'=>$before],['enabled'=>$enabled]);
        });
    }
    public static function username(string $u):string
    {
        $u=strtolower(trim($u));if(!preg_match('/^[a-z0-9_-]{1,80}$/D',$u))throw new InvalidArgumentException('Invalid Chess.com identity.');return $u;
    }
    public const DIGEST_OPTION_MIN=5;
    public const DIGEST_OPTION_MAX=10;
    public const DIGEST_DEFAULT_MATCHES=10;
    public const DIGEST_DEFAULT_DAYS=7;
    /** Missing fields in older subscriptions retain the default delivery options. */
    public static function digestOptions(array $p):array
    {
        $out=[];
        foreach(['digest_max_matches'=>self::DIGEST_DEFAULT_MATCHES,'digest_window_days'=>self::DIGEST_DEFAULT_DAYS] as $key=>$default){
            $v=array_key_exists($key,$p)?$p[$key]:$default;
            if((!is_int($v)&&!is_string($v))||!preg_match('/^(?:[5-9]|10)$/D',(string)$v))throw new InvalidArgumentException('Choose a whole number between 5 and 10 for each delivery option.');
            $out[$key]=(int)$v;
        }
        return $out;
    }
    public static function defaults():array
    {
        return ['frequency'=>'weekly','critical'=>false,'category'=>'all','variants'=>['standard','chess960'],'all_times'=>true,'time_controls'=>[],'timezone'=>'']+self::digestOptions([]);
    }
    public static function preferences(array $input):array
    {
        $freq=$input['frequency']??null;$cat=$input['category']??null;
        if(!in_array($freq,['daily','weekly','critical','custom'],true)||!in_array($cat,['league','all','friendly'],true))throw new InvalidArgumentException('Select a frequency and match category.');
        $variants=$input['variants']??[];
        if(!is_array($variants)||!$variants||count($variants)>2)throw new InvalidArgumentException('Select at least one valid variant.');
        foreach($variants as $v)if(!in_array($v,['standard','chess960'],true))throw new InvalidArgumentException('Select at least one valid variant.');
        $variants=array_values(array_intersect(['standard','chess960'],$variants));
        $all=($input['all_times']??null)==='1'||($input['all_times']??null)===true;
        $controls=$input['time_controls']??[];
        if(!is_array($controls)||count($controls)>count(self::CONTROLS))throw new InvalidArgumentException('Invalid time controls.');
        $valid=[];foreach($controls as $c){
            if(!is_string($c)&&!is_int($c))throw new InvalidArgumentException('Invalid time control.');
            if(!in_array((string)$c,array_map('strval',self::CONTROLS),true))throw new InvalidArgumentException('Invalid time control.');
            $valid[]=(int)$c;
        }
        $valid=array_values(array_intersect(self::CONTROLS,$valid));
        if(!$all&&!$valid)throw new InvalidArgumentException('Select at least one time control or all time controls.');
        $tz=$input['timezone']??'';
        if(!is_string($tz)||($tz!==''&&!in_array($tz,DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true)))throw new InvalidArgumentException('Select a valid time zone.');
        $schedule=[];
        if($freq==='custom'){
            $days=$input['digest_days']??[];$hour=$input['digest_hour']??null;
            if(!is_array($days)||!$days||count($days)>7||(!is_int($hour)&&!is_string($hour))||!preg_match('/^(?:[01]?[0-9]|2[0-3])$/D',(string)$hour))throw new InvalidArgumentException('Select at least one digest day and a valid local hour.');
            foreach($days as $day)if((!is_string($day)&&!is_int($day))||!preg_match('/^[1-7]$/D',(string)$day))throw new InvalidArgumentException('Invalid digest day.');
            $days=array_values(array_unique(array_map('intval',$days)));sort($days);
            $schedule=['digest_days'=>$days,'digest_hour'=>(int)$hour];
        }
        return $schedule+['frequency'=>$freq,'critical'=>$freq==='critical'||($input['critical']??null)==='1'||($input['critical']??null)===true,'category'=>$cat,
            'variants'=>$variants,'all_times'=>$all,'time_controls'=>$all?[]:$valid,'timezone'=>$tz]+self::digestOptions($input);
    }
    private static function email(string $value):string
    {
        $value=trim($value);
        if(strlen($value)>254||preg_match('/[\r\n\x00]/',$value)||!filter_var($value,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid email address.');
        return $value;
    }
    private function seal(string $username,string $email):string
    {
        $nonce=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $version=str_starts_with($username,'@pid:')?'v2':'v1';
        $cipher=sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($email,self::CLUB."\0".$username."\0".$version,$nonce,$this->key);
        return $version.':'.base64_encode($nonce.$cipher);
    }
    // Explicit projection is the only registry output, including administrative reads.
    private const SAFE='username,display_username,player_id,status,preferences,consent_version,consented_at,created_at,updated_at,revision,onboarding,schedule_after,(email_cipher IS NOT NULL) AS email_set';
    private static function project(array $row):array
    {
        return ['username'=>$row['display_username']??$row['username'],'record_key'=>$row['username'],'player_id'=>$row['player_id']??null,'status'=>$row['status'],'preferences'=>json_decode($row['preferences'],true,16,JSON_THROW_ON_ERROR),
            'consent_version'=>$row['consent_version'],'consented_at'=>$row['consented_at'],'created_at'=>$row['created_at'],
            'updated_at'=>$row['updated_at'],'revision'=>(int)$row['revision'],'schedule_after'=>(int)($row['schedule_after']??0),'configured'=>(int)$row['onboarding']===0,'email_set'=>(bool)$row['email_set']];
    }
    public function own(string $username):?array
    {
        $q=$this->db->prepare('SELECT '.self::SAFE.' FROM subscriptions WHERE club=? AND username=?');
        $q->execute([self::CLUB,self::recordKey($username)]);$row=$q->fetch();return $row?self::project($row):null;
    }
    private function event(string $user,string $kind,string $actor,?array $before,?array $after):void
    {
        $q=$this->db->prepare('INSERT INTO events(club,username,at,kind,actor,before_json,after_json) VALUES(?,?,?,?,?,?,?)');
        $q->execute([self::CLUB,$user,gmdate(DATE_ATOM),$kind,$actor,$before===null?null:json_encode($before,JSON_THROW_ON_ERROR),$after===null?null:json_encode($after,JSON_THROW_ON_ERROR)]);
    }
    public function save(string $username,array $input,?string $display=null,string $flow='legacy'):array
    {
        $username=self::recordKey($username);
        $id=str_starts_with($username,'@pid:')?substr($username,5):null;
        $display=$display===null?($id===null?$username:null):self::username($display);
        if($display===null)throw new InvalidArgumentException('A confirmed display username is required.');
        if(!in_array($flow,['legacy','register','configure'],true))throw new InvalidArgumentException('Invalid enrollment action.');
        $pref=$flow==='register'?null:self::preferences($input);
        if($flow!=='configure'&&($input['consent']??null)!=='1'&&($input['consent']??null)!==true)throw new InvalidArgumentException('Explicit consent is required.');
        $email=$input['email']??'';
        if(!is_string($email))throw new InvalidArgumentException('Invalid email address.');
        $email=trim($email);if($email!=='')$email=self::email($email);
        if($flow==='register'){
            if($id===null||$email==='')throw new InvalidArgumentException('A confirmed member and email address are required.');
            $this->verificationSchema();
        }
        if($flow==='configure'&&$email!=='')throw new InvalidArgumentException('Use the separate email registration form to change your address.');
        return $this->write(function()use($username,$input,$pref,$email,$id,$display,$flow){
            if(!$this->enrollmentEnabled())throw new InvalidArgumentException('Enrollment is paused.');
            $old=$this->own($username);$rev=(int)($old['revision']??0);
            if((string)($input['revision']??'')!==(string)$rev)throw new InvalidArgumentException('Preferences changed elsewhere; reload before saving.');
            if($flow==='configure'&&(!in_array($old['status']??'',['active','verified_unconfigured','paused'],true)||!($old['email_set']??false)||!($old['consent_version']??null)||$id===null))throw new InvalidArgumentException('Verify your email address before configuring notifications.');
            $newAddress=$email!=='';
            if($newAddress&&($old['status']??'')==='paused')throw new InvalidArgumentException('Resume notifications before changing your verified email address.');
            $onboarding=$flow==='register'?((($old['status']??'')==='active'&&($old['configured']??false))?0:1):($flow==='configure'?0:(($old['configured']??true)?0:1));
            if(!$newAddress&&(!($old['email_set']??false)||($old['status']??'')==='unsubscribed'))throw new InvalidArgumentException('An email address is required.');
            $now=gmdate(DATE_ATOM);$encoded=json_encode($pref??($old['preferences']??self::defaults()),JSON_THROW_ON_ERROR);
            $cipher=$newAddress?$this->seal($username,$email):null;
            $status=!$newAddress&&in_array($old['status']??'',['active','verified_unconfigured'],true)?($onboarding===0?'active':'verified_unconfigured'):'pending_verification'; // An unchanged verified address remains verified.
            if(!$newAddress&&($old['status']??'')==='paused')$status='paused';
            if($old===null){
                $q=$this->db->prepare('INSERT INTO subscriptions(club,username,status,email_cipher,preferences,consent_version,consented_at,created_at,updated_at,revision,player_id,display_username,onboarding) VALUES(?,?,?,?,?,?,?,?,?,1,?,?,?)');
                $q->execute([self::CLUB,$username,$status,$cipher,$encoded,self::CONSENT_VERSION,$now,$now,$now,$id,$display,$onboarding]);
                $kind='subscribed_pending_verification';
            }else{
                $q=$this->db->prepare('UPDATE subscriptions SET status=?,email_cipher=COALESCE(?,email_cipher),preferences=?,consent_version=?,consented_at=?,updated_at=?,resume_status=NULL,onboarding=?,revision=revision+1 WHERE club=? AND username=?');
                $q->execute([$status,$cipher,$encoded,self::CONSENT_VERSION,$now,$now,$onboarding,self::CLUB,$username]);
                $kind=$old['status']==='unsubscribed'?'resubscribed_pending_verification':($newAddress?'email_changed_pending_verification':'preferences_updated');
            }
            $new=$this->own($username);$this->event($username,$kind,$display,$old,$new);
            // Email registration and queue entry succeed or roll back together.
            if($flow==='register')$this->queueVerification($username,time());
            return $new;
        });
    }
    /** Separate consent-preserving member action. A revision change revokes
     * queued permissions and old plans; paused status also fails old-runtime gates. */
    public function setNotificationsPaused(string $key,bool $paused,int $revision,int $now):void
    {
        $key=self::recordKey($key);$this->sender();
        $this->write(function()use($key,$paused,$revision,$now){
            $old=$this->own($key);
            if(!$old||$old['revision']!==$revision||!in_array($old['status'],['active','paused'],true)||!$old['configured']||!$old['email_set']||!$old['consent_version'])throw new InvalidArgumentException('Subscription changed. Reload before changing notification status.');
            $state=$paused?'paused':'active';if($state===$old['status'])return;
            $this->db->prepare('UPDATE subscriptions SET status=?,schedule_after=?,updated_at=?,revision=revision+1 WHERE club=? AND username=? AND revision=?')->execute([$state,$now,gmdate(DATE_ATOM,$now),self::CLUB,$key,$revision]);
            $this->db->prepare("UPDATE pra_sender_jobs SET state='cancelled',reason='Subscriber changed notification status',updated=? WHERE record_key=? AND state='queued'")->execute([$now,$key]);
            $this->event($key,$paused?'notifications_paused':'notifications_resumed',$old['username'],$old,$this->own($key));
        });
    }
    public function unsubscribe(string $username):void
    {
        $username=self::recordKey($username);
        $this->write(fn()=>$this->withdraw($username));
    }
    private function withdraw(string $key,bool $fromLink=false):bool
    {
        $old=$this->own($key);if(!$old||$old['status']==='unsubscribed')return false;
        $q=$this->db->prepare("UPDATE subscriptions SET status='unsubscribed',email_cipher=NULL,resume_status=NULL,updated_at=?,revision=revision+1 WHERE club=? AND username=?");
        $q->execute([gmdate(DATE_ATOM),self::CLUB,$key]);
        $this->event($key,'unsubscribed',$fromLink?'email_link':$old['username'],$old,$this->own($key));return true;
    }
    public function delivery():DeliveryStore
    {
        $this->planning();require_once __DIR__.'/DeliveryStore.php';return new DeliveryStore($this->db);
    }
    public function sender():SenderStore
    {
        $this->delivery();require_once __DIR__.'/SenderStore.php';return new SenderStore($this->db);
    }
    public function capacity(string $webRoot):SmtpCapacity
    {
        require_once __DIR__.'/SmtpCapacity.php';
        return new SmtpCapacity($this->db,self::privateRoot($webRoot));
    }
    /** Existing automatic lane clocks share one five-minute cooldown in G2.
     * No additional state or reconstruction of manual verification is required. */
    public function automaticDeliveryDue(int $now):bool
    {
        $tables=$this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('pra_sender_clock','pra_verification_worker')")->fetchAll(PDO::FETCH_COLUMN);
        foreach($tables as $table){
            $last=$table==='pra_sender_clock'?(int)$this->db->query('SELECT last_attempt FROM pra_sender_clock WHERE id=1')->fetchColumn():(int)$this->db->query("SELECT last_attempt FROM pra_verification_worker WHERE club='promote-to-king'")->fetchColumn();
            if($last>$now-300)return false;
        }
        return true;
    }
    /** Decrypt a current active address only for a reserved live attempt. */
    public function recruitmentAddress(int $planId,string $key,int $revision,int $now):string
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Protected transport requires CLI.');
        $sender=$this->sender();
        if(!$sender->stillCurrent($planId,$now))throw new RuntimeException('Current live reservation required.');
        $q=$this->db->prepare("SELECT s.email_cipher FROM subscriptions s JOIN pra_sender_jobs j ON j.record_key=s.username AND j.revision=s.revision WHERE s.club=? AND s.username=? AND s.revision=? AND s.status='active' AND s.onboarding=0 AND s.consent_version IS NOT NULL AND j.plan_id=? AND j.state='sending'");
        $q->execute([self::CLUB,$key,$revision,$planId]);$cipher=$q->fetchColumn();
        if(!is_string($cipher)||!str_starts_with($cipher,'v2:'))throw new RuntimeException('Address unavailable.');
        $bytes=base64_decode(substr($cipher,3),true);
        if($bytes===false||strlen($bytes)<40)throw new RuntimeException('Address unavailable.');
        $email=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes,24),self::CLUB."\0".$key."\0v2",substr($bytes,0,24),$this->key);
        if($email===false)throw new RuntimeException('Address unavailable.');
        return self::email($email);
    }
    /** CLI transport only: stable, opaque bearer link for the current address.
     * Preference revisions do not revoke unsubscribe; replacement/withdrawal does.
     * The token is not returned in any browser/admin projection or stored in plaintext. */
    public function unsubscribeLink(string $key,int $revision):string
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Protected transport requires CLI.');
        $key=self::recordKey($key);$this->delivery();
        return $this->write(function()use($key,$revision){
            $q=$this->db->prepare("SELECT email_cipher FROM subscriptions WHERE club=? AND username=? AND revision=? AND player_id IS NOT NULL AND status='active' AND onboarding=0 AND consent_version IS NOT NULL AND email_cipher IS NOT NULL");
            $q->execute([self::CLUB,$key,$revision]);$cipher=$q->fetchColumn();
            if(!is_string($cipher)||$cipher==='')throw new InvalidArgumentException('Current configured subscription required.');
            $secret=hash_hmac('sha256','p2k-pra-unsubscribe-key-v1',$this->key,true);
            try{$token=hash_hmac('sha256',"p2k-pra-unsubscribe-v1\0".$key."\0".$cipher,$secret);}
            finally{sodium_memzero($secret);}
            $q=$this->db->prepare('INSERT INTO pra_unsubscribe_tokens(record_key,token_hash) VALUES(?,?) ON CONFLICT(record_key) DO UPDATE SET token_hash=excluded.token_hash');$q->execute([$key,hash('sha256',$token)]);
            return 'https://www.promotetoking.org/emailalerts/?unsubscribe=1#unsubscribe='.$token;
        });
    }
    /** Anonymous, explicit POST using an unguessable bearer capability. No Green or OAuth. */
    public function unsubscribeWithToken(string $token):bool
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))return false;
        $this->delivery();
        return $this->write(function()use($token){
            $q=$this->db->prepare('SELECT record_key FROM pra_unsubscribe_tokens WHERE token_hash=?');$q->execute([hash('sha256',$token)]);$key=$q->fetchColumn();
            return is_string($key)&&$this->withdraw($key,true);
        });
    }
    public function list(string $search='',int $page=1,int $size=50):array
    {
        $page=max(1,min(100000,$page));$size=max(1,min(100,$size));
        $search=strtolower(trim($search));
        if($search!==''&&!preg_match('/^[a-z0-9_-]{1,80}$/D',$search))throw new InvalidArgumentException('Search by Chess.com username.');
        $where="club=? AND (?='' OR instr(COALESCE(display_username,username),?)>0)";
        $q=$this->db->prepare('SELECT COUNT(*) FROM subscriptions WHERE '.$where);$q->execute([self::CLUB,$search,$search]);$total=(int)$q->fetchColumn();
        $q=$this->db->prepare('SELECT '.self::SAFE.' FROM subscriptions WHERE '.$where.' ORDER BY COALESCE(display_username,username),username LIMIT ? OFFSET ?');
        $q->bindValue(1,self::CLUB);$q->bindValue(2,$search);$q->bindValue(3,$search);$q->bindValue(4,$size,PDO::PARAM_INT);$q->bindValue(5,($page-1)*$size,PDO::PARAM_INT);$q->execute();
        return ['rows'=>array_map([self::class,'project'],$q->fetchAll()),'total'=>$total,'page'=>$page,'size'=>$size];
    }
    /** Stable keyset scan. No recipient address or ciphertext is selected. */
    public function planningBatch(string $after,int $limit=50):array
    {
        $limit=max(1,min(100,$limit));
        $q=$this->db->prepare('SELECT '.self::SAFE." FROM subscriptions WHERE club=? AND username>? AND player_id IS NOT NULL AND onboarding=0 AND status IN ('active','pending_verification','suspended_membership') ORDER BY username LIMIT ?");
        $q->bindValue(1,self::CLUB);$q->bindValue(2,$after);$q->bindValue(3,$limit,PDO::PARAM_INT);$q->execute();
        return array_map([self::class,'project'],$q->fetchAll());
    }
    public function performance():Performance
    {
        require_once __DIR__.'/Performance.php';
        return new Performance($this->db);
    }
    public function planning():PlanningStore
    {
        require_once __DIR__.'/PlanningStore.php';
        return new PlanningStore($this->db);
    }
    /** Separate opt-in verification queue, never a recruitment delivery authorization. */
    private function verificationSchema():void
    {
        if($this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pra_verification'")->fetchColumn()!==false)return;
        $this->write(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS pra_verification (record_key TEXT PRIMARY KEY,revision INTEGER NOT NULL,state TEXT NOT NULL,requested INTEGER NOT NULL,updated INTEGER NOT NULL,expires INTEGER,token_hash TEXT,attempt TEXT,reason TEXT NOT NULL DEFAULT '');
                CREATE INDEX IF NOT EXISTS pra_verification_state ON pra_verification(state,updated);
                CREATE TRIGGER IF NOT EXISTS pra_verification_revision AFTER UPDATE OF revision ON subscriptions WHEN NEW.revision<>OLD.revision BEGIN
                    UPDATE pra_verification SET state='cancelled',token_hash=NULL,attempt=NULL,reason='subscription_changed',updated=CAST(strftime('%s','now') AS INTEGER) WHERE record_key=OLD.username AND state IN ('queued','sending','sent');
                END;");
        });
    }
    public function verificationStatus(string $key):?array
    {
        $key=self::recordKey($key);$this->verificationSchema();
        $q=$this->db->prepare('SELECT state,requested,updated,expires,reason,revision FROM pra_verification WHERE record_key=?');$q->execute([$key]);$r=$q->fetch();return $r?:null;
    }
    public function verificationCounts():array
    {
        $this->verificationSchema();$out=[];
        foreach($this->db->query('SELECT state,COUNT(*) AS n FROM pra_verification GROUP BY state')->fetchAll() as $r)$out[$r['state']]=(int)$r['n'];
        return $out;
    }
    public function requestVerification(string $key,int $now):void
    {
        $key=self::recordKey($key);$this->verificationSchema();
        $this->write(fn()=>$this->queueVerification($key,$now));
    }
    private function queueVerification(string $key,int $now):void
    {
            $s=$this->own($key);
            if(!$this->enrollmentEnabled()||!$s||!$s['player_id']||$s['status']!=='pending_verification'||!$s['email_set']||!$s['consent_version'])throw new InvalidArgumentException('A current pending subscription is required.');
            $old=$this->verificationStatus($key);
            if($old&&($now-(int)$old['requested']<600||($old['state']==='sending'&&$now-(int)$old['updated']<900)))throw new InvalidArgumentException('A verification request was made recently. Please retry later.');
            if($old&&$old['state']==='queued'&&(int)$old['revision']===$s['revision']&&$now-(int)$old['requested']<86400)throw new InvalidArgumentException('Your verification request is already queued.');
            $q=$this->db->prepare("INSERT INTO pra_verification(record_key,revision,state,requested,updated) VALUES(?,?,'queued',?,?) ON CONFLICT(record_key) DO UPDATE SET revision=excluded.revision,state='queued',requested=excluded.requested,updated=excluded.updated,expires=NULL,token_hash=NULL,attempt=NULL,reason=''");
            $q->execute([$key,$s['revision'],$now,$now]);$this->event($key,'verification_requested',$s['username'],null,null);
            $this->db->prepare("UPDATE subscriptions SET onboarding=1 WHERE club=? AND username=? AND onboarding=2")->execute([self::CLUB,$key]);
            $this->db->prepare("DELETE FROM pra_verification WHERE record_key IN (SELECT record_key FROM pra_verification WHERE updated<? AND state IN ('verified','failed','cancelled') LIMIT 50)")->execute([$now-90*86400]);
    }
    /** Once-only migration of previously consented pending enrollments.
     * Never requeue a recorded failed, sent, cancelled or in-flight request. */
    public function initialVerificationBackfill(int $now):void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Verification worker requires CLI.');
        $this->verificationSchema();
        $this->write(function()use($now){
            if(!$this->enrollmentEnabled()||!$this->verificationWorkerState()['enabled'])return;
            $q=$this->db->prepare("SELECT username FROM subscriptions WHERE club=? AND onboarding=2 AND status='pending_verification' AND player_id IS NOT NULL AND email_cipher IS NOT NULL AND consent_version IS NOT NULL ORDER BY username LIMIT 5");$q->execute([self::CLUB]);
            foreach($q->fetchAll() as $r){
                $key=$r['username'];
                // Terminal verification rows may have been pruned; consent history is retained.
                $history=$this->db->prepare("SELECT 1 FROM events WHERE club=? AND username=? AND kind='verification_requested' LIMIT 1");$history->execute([self::CLUB,$key]);
                if(!$this->verificationStatus($key)&&$history->fetchColumn()===false)$this->queueVerification($key,$now);
                else $this->db->prepare("UPDATE subscriptions SET onboarding=1 WHERE club=? AND username=? AND onboarding=2")->execute([self::CLUB,$key]);
            }
        });
    }
    /** Separate opt-in worker state. No migration of existing consent or verification records. */
    private function verificationWorkerSchema():void
    {
        if($this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pra_verification_worker'")->fetchColumn()!==false)return;
        $this->write(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS pra_verification_worker (club TEXT PRIMARY KEY,enabled INTEGER NOT NULL DEFAULT 0,last_attempt INTEGER NOT NULL DEFAULT 0,last_finished INTEGER NOT NULL DEFAULT 0,last_status TEXT NOT NULL DEFAULT 'never')");
            $this->db->prepare('INSERT OR IGNORE INTO pra_verification_worker(club) VALUES(?)')->execute([self::CLUB]);
        });
    }
    public function verificationWorkerState():array
    {
        $this->verificationWorkerSchema();$q=$this->db->prepare('SELECT enabled,last_attempt,last_finished,last_status FROM pra_verification_worker WHERE club=?');$q->execute([self::CLUB]);$r=$q->fetch();
        if(!$r)throw new RuntimeException('Verification worker settings unavailable.');
        return ['enabled'=>(int)$r['enabled']===1,'last_attempt'=>(int)$r['last_attempt'],'last_finished'=>(int)$r['last_finished'],'last_status'=>(string)$r['last_status']];
    }
    public function setVerificationWorker(bool $enabled,string $actor):void
    {
        $this->verificationWorkerSchema();$actor=self::username($actor);
        $this->write(function()use($enabled,$actor){
            if($this->verificationWorkerState()['enabled']===$enabled)return;
            $this->db->prepare('UPDATE pra_verification_worker SET enabled=? WHERE club=?')->execute([(int)$enabled,self::CLUB]);
            $this->event('@settings',$enabled?'automatic_verification_enabled':'automatic_verification_paused',$actor,null,null);
        });
    }
    public function verificationDue(int $now,int $interval=300):bool
    {
        $state=$this->verificationWorkerState();if(!$state['enabled']||!$this->enrollmentEnabled()||$state['last_attempt']>$now-$interval)return false;
        $this->verificationSchema();
        $q=$this->db->prepare("SELECT 1 FROM pra_verification WHERE (state='queued' AND requested>=? AND updated<=?) OR (state='queued' AND requested<?) OR (state='sending' AND updated<?) OR (state='sent' AND expires<=?) LIMIT 1");
        $q->execute([$now-86400,$now,$now-86400,$now-900,$now]);if($q->fetchColumn()!==false)return true;
        $q=$this->db->prepare("SELECT 1 FROM subscriptions WHERE club=? AND onboarding=2 AND status='pending_verification' AND player_id IS NOT NULL AND email_cipher IS NOT NULL AND consent_version IS NOT NULL LIMIT 1");$q->execute([self::CLUB]);return $q->fetchColumn()!==false;
    }
    /** Expired/ambiguous work is terminal, never silently requeued. */
    public function verificationSweep(int $now):void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Verification worker requires CLI.');
        $this->verificationSchema();
        $this->write(function()use($now){
            $q=$this->db->prepare("SELECT record_key,state FROM pra_verification WHERE (state='queued' AND requested<?) OR (state='sending' AND updated<?) OR (state='sent' AND expires<=?) ORDER BY updated LIMIT 20");$q->execute([$now-86400,$now-900,$now]);
            foreach($q->fetchAll() as $r){
                $this->db->prepare("UPDATE pra_verification SET state='failed',reason=?,updated=?,token_hash=NULL,attempt=NULL WHERE record_key=? AND state=?")->execute([$r['state']==='sending'?'transport_not_confirmed':'request_expired',$now,$r['record_key'],$r['state']]);
                $this->event($r['record_key'],'verification_request_expired','scheduler',null,null);
            }
        });
    }
    public function queuedVerifications(int $now):array
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Verification worker requires CLI.');
        $this->verificationSchema();$q=$this->db->prepare("SELECT v.record_key,s.player_id,v.revision,v.requested FROM pra_verification v JOIN subscriptions s ON s.club=? AND s.username=v.record_key AND s.revision=v.revision WHERE v.state='queued' AND v.requested>=? AND s.status='pending_verification' AND s.player_id IS NOT NULL AND s.email_cipher IS NOT NULL AND s.consent_version IS NOT NULL ORDER BY v.updated,v.record_key LIMIT 5");$q->execute([self::CLUB,$now-86400]);return $q->fetchAll();
    }
    public function deferVerification(string $key,int $revision,int $requested,int $now,bool $notMember=false):void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Verification worker requires CLI.');
        $key=self::recordKey($key);$this->write(function()use($key,$revision,$requested,$now,$notMember){
            $q=$this->db->prepare("UPDATE pra_verification SET state=?,reason=?,updated=? WHERE record_key=? AND revision=? AND requested=? AND state='queued'");
            $q->execute([$notMember?'cancelled':'queued',$notMember?'membership_ended':'identity_deferred',$now,$key,$revision,$requested]);
            if($notMember&&$q->rowCount())$this->event($key,'verification_membership_ended','scheduler',null,null);
        });
    }
    /** One automatic attempt per five minutes across concurrent workers. */
    public function reserveVerificationAttempt(int $now,int $interval=300):bool
    {
        if(PHP_SAPI!=='cli')return false;
        $this->verificationWorkerSchema();
        return $this->write(function()use($now,$interval){
            if(!$this->enrollmentEnabled())return false;
            $q=$this->db->prepare("UPDATE pra_verification_worker SET last_attempt=?,last_status='attempting' WHERE club=? AND enabled=1 AND last_attempt<=?");
            $q->execute([$now,self::CLUB,$now-$interval]);return $q->rowCount()===1;
        });
    }
    public function finishVerificationWorker(string $status,int $now):void
    {
        if(PHP_SAPI!=='cli'||!in_array($status,['smtp_accepted','transport_not_confirmed','deferred','no_current_request'],true))throw new RuntimeException('Invalid verification worker result.');
        $this->db->prepare('UPDATE pra_verification_worker SET last_finished=?,last_status=? WHERE club=?')->execute([$now,$status,self::CLUB]);
    }
    public function verificationPage(int $page):array
    {
        $this->verificationSchema();$total=(int)$this->db->query('SELECT COUNT(*) FROM pra_verification')->fetchColumn();
        $page=max(1,min(max(1,(int)ceil($total/10)),$page));
        $q=$this->db->prepare('SELECT COALESCE(s.display_username,s.username,v.record_key) AS username,v.state,v.requested,v.updated,v.reason FROM pra_verification v LEFT JOIN subscriptions s ON s.club=? AND s.username=v.record_key ORDER BY v.updated DESC,v.record_key LIMIT 10 OFFSET ?');
        $q->bindValue(1,self::CLUB);$q->bindValue(2,($page-1)*10,PDO::PARAM_INT);$q->execute();
        return ['rows'=>$q->fetchAll(),'total'=>$total,'page'=>$page,'size'=>10];
    }
    /** Explicit operator or opt-in worker CLI only; atomic single-request claim. */
    public function claimVerification(string $key,int $now):?array
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Verification transport requires CLI.');
        $key=self::recordKey($key);$this->verificationSchema();
        return $this->write(function()use($key,$now){
            $s=$this->own($key);$v=$this->verificationStatus($key);
            if(!$this->enrollmentEnabled()||!$s||!$s['player_id']||$s['status']!=='pending_verification'||!$s['email_set']||!$s['consent_version']||!$v||$v['state']!=='queued'||(int)$v['revision']!==$s['revision']||(int)$v['requested']<$now-86400)return null;
            $q=$this->db->prepare('SELECT email_cipher FROM subscriptions WHERE club=? AND username=? AND revision=?');$q->execute([self::CLUB,$key,$s['revision']]);$cipher=$q->fetchColumn();
            if(!is_string($cipher)||!str_starts_with($cipher,'v2:'))throw new RuntimeException('Address unavailable.');
            $bytes=base64_decode(substr($cipher,3),true);
            if($bytes===false||strlen($bytes)<40)throw new RuntimeException('Address unavailable.');
            $email=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes,24),self::CLUB."\0".$key."\0v2",substr($bytes,0,24),$this->key);
            if($email===false)throw new RuntimeException('Address unavailable.');
            $token=bin2hex(random_bytes(32));$attempt=bin2hex(random_bytes(16));
            $q=$this->db->prepare("UPDATE pra_verification SET state='sending',token_hash=?,attempt=?,expires=?,updated=?,reason='' WHERE record_key=? AND state='queued'");
            $q->execute([hash('sha256',$token),$attempt,$now+86400,$now,$key]);
            return ['record_key'=>$key,'revision'=>$s['revision'],'username'=>$s['username'],'recipient'=>self::email($email),'token'=>$token,'attempt'=>$attempt];
        });
    }
    public function verificationStillCurrent(string $key,int $revision,string $attempt,int $now):bool
    {
        if(PHP_SAPI!=='cli')return false;
        $q=$this->db->prepare("SELECT 1 FROM pra_verification v JOIN subscriptions s ON s.club=? AND s.username=v.record_key AND s.revision=v.revision WHERE v.record_key=? AND v.revision=? AND v.attempt=? AND v.state='sending' AND v.expires>? AND s.status='pending_verification' AND s.consent_version IS NOT NULL AND s.email_cipher IS NOT NULL");
        $q->execute([self::CLUB,self::recordKey($key),$revision,$attempt,$now]);return $this->enrollmentEnabled()&&$q->fetchColumn()!==false;
    }
    public function finishVerification(string $key,string $attempt,bool $accepted,int $now,string $actor='operator'):void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Verification transport requires CLI.');
        $key=self::recordKey($key);
        $actor=self::username($actor);$this->write(function()use($key,$attempt,$accepted,$now,$actor){
            // No automatic retries. A lost final SMTP acknowledgement is ambiguous.
            $q=$this->db->prepare("UPDATE pra_verification SET state=?,updated=?,reason=?,attempt=NULL,token_hash=CASE WHEN CAST(? AS INTEGER)=1 THEN token_hash ELSE NULL END WHERE record_key=? AND attempt=? AND state='sending'");
            $q->execute([$accepted?'sent':'failed',$now,$accepted?'smtp_accepted':'transport_not_confirmed',(int)$accepted,$key,$attempt]);
            if($q->rowCount())$this->event($key,$accepted?'verification_mail_accepted':'verification_mail_not_confirmed',$actor,null,null);
        });
    }
    public function confirmVerification(string $key,string $token,int $now):void
    {
        $key=self::recordKey($key);$this->verificationSchema();
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new InvalidArgumentException('Invalid or expired verification code.');
        $this->write(function()use($key,$token,$now){
            $s=$this->own($key);
            $q=$this->db->prepare("SELECT token_hash,revision,expires FROM pra_verification WHERE record_key=? AND state='sent'");$q->execute([$key]);$v=$q->fetch();
            if(!$s||!$s['player_id']||$s['status']!=='pending_verification'||!$s['email_set']||!$s['consent_version']||!$v||(int)$v['revision']!==$s['revision']||(int)$v['expires']<=$now||!is_string($v['token_hash'])||!hash_equals($v['token_hash'],hash('sha256',$token)))throw new InvalidArgumentException('Invalid or expired verification code.');
            $this->db->prepare("UPDATE pra_verification SET state='verified',token_hash=NULL,attempt=NULL,updated=?,reason='' WHERE record_key=?")->execute([$now,$key]);
            $this->db->prepare("UPDATE subscriptions SET status=CASE WHEN onboarding=0 THEN 'active' ELSE 'verified_unconfigured' END,onboarding=CASE WHEN onboarding=2 THEN 1 ELSE onboarding END,revision=revision+1,updated_at=? WHERE club=? AND username=? AND revision=?")->execute([gmdate(DATE_ATOM,$now),self::CLUB,$key,$s['revision']]);
            $this->event($key,'email_verified',$s['username'],$s,$this->own($key));
        });
    }
    public function counts():array
    {
        $q=$this->db->prepare('SELECT status,COUNT(*) AS n FROM subscriptions WHERE club=? GROUP BY status');$q->execute([self::CLUB]);$out=['pending_verification'=>0,'unsubscribed'=>0,'active'=>0,'paused'=>0,'verified_unconfigured'=>0,'suspended_membership'=>0];
        foreach($q->fetchAll() as $row)$out[$row['status']]=(int)$row['n'];return $out;
    }
    public function historyPage(string $user,int $page):array
    {
        $q=$this->db->prepare('SELECT COUNT(*) FROM events WHERE club=? AND username=?');$q->execute([self::CLUB,self::recordKey($user)]);
        $total=(int)$q->fetchColumn();$page=max(1,min(100000,max(1,(int)ceil($total/10)),$page));
        return ['rows'=>$this->history($user,$page,10),'total'=>$total,'page'=>$page,'size'=>10];
    }
    public function history(string $user,int $page=1,int $size=50):array
    {
        $size=max(1,min(100,$size));
        $q=$this->db->prepare('SELECT id,at,kind,actor,before_json,after_json FROM events WHERE club=? AND username=? ORDER BY id DESC LIMIT ? OFFSET ?');
        $q->bindValue(1,self::CLUB);$q->bindValue(2,self::recordKey($user));$q->bindValue(3,$size,PDO::PARAM_INT);$q->bindValue(4,(max(1,min(100000,$page))-1)*$size,PDO::PARAM_INT);$q->execute();
        return array_map(static function($row){return ['id'=>(int)$row['id'],'at'=>$row['at'],'kind'=>$row['kind'],'actor'=>$row['actor'],
            'before'=>$row['before_json']===null?null:json_decode($row['before_json'],true,16,JSON_THROW_ON_ERROR),
            'after'=>$row['after_json']===null?null:json_decode($row['after_json'],true,16,JSON_THROW_ON_ERROR)];},$q->fetchAll());
    }
}
