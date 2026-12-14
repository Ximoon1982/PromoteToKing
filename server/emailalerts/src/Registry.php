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
                return new self($db,$key);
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
        return new self(self::connect($dp),$key);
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
    public static function defaults():array
    {
        return ['frequency'=>'weekly','critical'=>false,'category'=>'all','variants'=>['standard','chess960'],'all_times'=>true,'time_controls'=>[],'timezone'=>''];
    }
    public static function preferences(array $input):array
    {
        $freq=$input['frequency']??null;$cat=$input['category']??null;
        if(!in_array($freq,['daily','weekly','critical'],true)||!in_array($cat,['league','all','friendly'],true))throw new InvalidArgumentException('Select a frequency and match category.');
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
        return ['frequency'=>$freq,'critical'=>$freq==='critical'||($input['critical']??null)==='1'||($input['critical']??null)===true,'category'=>$cat,
            'variants'=>$variants,'all_times'=>$all,'time_controls'=>$all?[]:$valid,'timezone'=>$tz];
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
        $cipher=sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($email,self::CLUB."\0".$username."\0v1",$nonce,$this->key);
        return 'v1:'.base64_encode($nonce.$cipher);
    }
    // Explicit projection is the only registry output, including administrative reads.
    private const SAFE='username,status,preferences,consent_version,consented_at,created_at,updated_at,revision,(email_cipher IS NOT NULL) AS email_set';
    private static function project(array $row):array
    {
        return ['username'=>$row['username'],'status'=>$row['status'],'preferences'=>json_decode($row['preferences'],true,16,JSON_THROW_ON_ERROR),
            'consent_version'=>$row['consent_version'],'consented_at'=>$row['consented_at'],'created_at'=>$row['created_at'],
            'updated_at'=>$row['updated_at'],'revision'=>(int)$row['revision'],'email_set'=>(bool)$row['email_set']];
    }
    public function own(string $username):?array
    {
        $q=$this->db->prepare('SELECT '.self::SAFE.' FROM subscriptions WHERE club=? AND username=?');
        $q->execute([self::CLUB,self::username($username)]);$row=$q->fetch();return $row?self::project($row):null;
    }
    private function event(string $user,string $kind,string $actor,?array $before,?array $after):void
    {
        $q=$this->db->prepare('INSERT INTO events(club,username,at,kind,actor,before_json,after_json) VALUES(?,?,?,?,?,?,?)');
        $q->execute([self::CLUB,$user,gmdate(DATE_ATOM),$kind,$actor,$before===null?null:json_encode($before,JSON_THROW_ON_ERROR),$after===null?null:json_encode($after,JSON_THROW_ON_ERROR)]);
    }
    public function save(string $username,array $input):array
    {
        $username=self::username($username);
        $pref=self::preferences($input);
        if(($input['consent']??null)!=='1'&&($input['consent']??null)!==true)throw new InvalidArgumentException('Explicit consent is required.');
        $email=$input['email']??'';
        if(!is_string($email))throw new InvalidArgumentException('Invalid email address.');
        $email=trim($email);if($email!=='')$email=self::email($email);
        return $this->write(function()use($username,$input,$pref,$email){
            if(!$this->enrollmentEnabled())throw new InvalidArgumentException('Enrollment is paused.');
            $old=$this->own($username);$rev=(int)($old['revision']??0);
            if((string)($input['revision']??'')!==(string)$rev)throw new InvalidArgumentException('Preferences changed elsewhere; reload before saving.');
            $newAddress=$email!=='';
            if(!$newAddress&&(!($old['email_set']??false)||($old['status']??'')==='unsubscribed'))throw new InvalidArgumentException('An email address is required.');
            $now=gmdate(DATE_ATOM);$encoded=json_encode($pref,JSON_THROW_ON_ERROR);
            $cipher=$newAddress?$this->seal($username,$email):null;
            $status='pending_verification'; // No activation until future verified opt-in transport.
            if($old===null){
                $q=$this->db->prepare('INSERT INTO subscriptions(club,username,status,email_cipher,preferences,consent_version,consented_at,created_at,updated_at,revision) VALUES(?,?,?,?,?,?,?,?,?,1)');
                $q->execute([self::CLUB,$username,$status,$cipher,$encoded,self::CONSENT_VERSION,$now,$now,$now]);
                $kind='subscribed_pending_verification';
            }else{
                $q=$this->db->prepare('UPDATE subscriptions SET status=?,email_cipher=COALESCE(?,email_cipher),preferences=?,consent_version=?,consented_at=?,updated_at=?,revision=revision+1 WHERE club=? AND username=?');
                $q->execute([$status,$cipher,$encoded,self::CONSENT_VERSION,$now,$now,self::CLUB,$username]);
                $kind=$old['status']==='unsubscribed'?'resubscribed_pending_verification':($newAddress?'email_changed_pending_verification':'preferences_updated');
            }
            $new=$this->own($username);$this->event($username,$kind,$username,$old,$new);return $new;
        });
    }
    public function unsubscribe(string $username):void
    {
        $username=self::username($username);
        $this->write(function()use($username){
            $old=$this->own($username);if(!$old||$old['status']==='unsubscribed')return;
            $q=$this->db->prepare("UPDATE subscriptions SET status='unsubscribed',email_cipher=NULL,updated_at=?,revision=revision+1 WHERE club=? AND username=?");
            $q->execute([gmdate(DATE_ATOM),self::CLUB,$username]);
            $this->event($username,'unsubscribed',$username,$old,$this->own($username));
        });
    }
    public function list(string $search='',int $page=1,int $size=50):array
    {
        $page=max(1,min(100000,$page));$size=max(1,min(100,$size));
        $search=strtolower(trim($search));
        if($search!==''&&!preg_match('/^[a-z0-9_-]{1,80}$/D',$search))throw new InvalidArgumentException('Search by Chess.com username.');
        $where="club=? AND (?='' OR instr(username,?)>0)";
        $q=$this->db->prepare('SELECT COUNT(*) FROM subscriptions WHERE '.$where);$q->execute([self::CLUB,$search,$search]);$total=(int)$q->fetchColumn();
        $q=$this->db->prepare('SELECT '.self::SAFE.' FROM subscriptions WHERE '.$where.' ORDER BY username LIMIT ? OFFSET ?');
        $q->bindValue(1,self::CLUB);$q->bindValue(2,$search);$q->bindValue(3,$search);$q->bindValue(4,$size,PDO::PARAM_INT);$q->bindValue(5,($page-1)*$size,PDO::PARAM_INT);$q->execute();
        return ['rows'=>array_map([self::class,'project'],$q->fetchAll()),'total'=>$total,'page'=>$page,'size'=>$size];
    }
    public function counts():array
    {
        $q=$this->db->prepare('SELECT status,COUNT(*) AS n FROM subscriptions WHERE club=? GROUP BY status');$q->execute([self::CLUB]);$out=['pending_verification'=>0,'unsubscribed'=>0,'active'=>0];
        foreach($q->fetchAll() as $row)$out[$row['status']]=(int)$row['n'];return $out;
    }
    public function history(string $user,int $page=1):array
    {
        $q=$this->db->prepare('SELECT id,at,kind,actor,before_json,after_json FROM events WHERE club=? AND username=? ORDER BY id DESC LIMIT 50 OFFSET ?');
        $q->bindValue(1,self::CLUB);$q->bindValue(2,self::username($user));$q->bindValue(3,(max(1,min(100000,$page))-1)*50,PDO::PARAM_INT);$q->execute();
        return array_map(static function($row){return ['id'=>(int)$row['id'],'at'=>$row['at'],'kind'=>$row['kind'],'actor'=>$row['actor'],
            'before'=>$row['before_json']===null?null:json_decode($row['before_json'],true,16,JSON_THROW_ON_ERROR),
            'after'=>$row['after_json']===null?null:json_decode($row['after_json'],true,16,JSON_THROW_ON_ERROR)];},$q->fetchAll());
    }
}
