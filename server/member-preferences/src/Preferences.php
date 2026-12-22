<?php
declare(strict_types=1);

namespace P2K\MemberPreferences;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use P2K\Shared\FilesystemCache;

final class RevisionConflict extends RuntimeException {}

/** Independent per-account display defaults, never PRA settings. */
final class Preferences
{
    public const DEFAULTS = [
        'timezone'=>'automatic', 'variant'=>'all', 'category'=>'all',
        'duration'=>'all', 'eligibility'=>'eligible',
    ];
    private const OPTIONS = [
        'variant'=>['all','classical','chess960'],
        'category'=>['all','league','friendly'],
        'duration'=>['all','short','long'],
        'eligibility'=>['eligible','all'],
    ];
    public static function validate(mixed $value): array
    {
        if (!is_array($value) || count($value)!==count(self::DEFAULTS) || array_diff_key($value,self::DEFAULTS)) {
            throw new InvalidArgumentException('Invalid preferences.');
        }
        foreach(self::OPTIONS as $key=>$options) {
            if (!in_array($value[$key]??null,$options,true)) throw new InvalidArgumentException('Invalid preference: '.$key.'.');
        }
        $zone=$value['timezone']??null;
        if(!is_string($zone)||strlen($zone)>100||($zone!=='automatic'&&$zone!=='UTC'&&!in_array($zone,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true))) {
            throw new InvalidArgumentException('Invalid time zone.');
        }
        return array_replace(self::DEFAULTS,$value);
    }
    /** The OAuth subject is stable across username changes and never exposed. */
    public static function accountKey(array $profile): string
    {
        $subject=$profile['subject']??null;
        if(is_string($subject)&&$subject!==''&&strlen($subject)<=1024) return hash('sha256','chesscom-subject:'.$subject);
        $id=$profile['playerId']??null;
        if((is_int($id)||is_string($id))&&preg_match('/^[1-9][0-9]{0,18}$/D',(string)$id)) return hash('sha256','chesscom-player:'.$id);
        throw new RuntimeException('Stable account identity unavailable.');
    }
    public function __construct(private readonly string $directory) {}
    private function path(): string { return $this->directory.'/preferences.sqlite'; }
    private function open(bool $write): PDO
    {
        if($write){
            FilesystemCache::ensureProtectedDirectory($this->directory);
            if(!is_file($this->directory.'/.htaccess')||is_link($this->directory)) throw new RuntimeException('Unable to secure preference storage.');
        }
        if(is_link($this->path())) throw new RuntimeException('Invalid preference storage.');
        $db=new PDO('sqlite:'.$this->path(),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=3000');
        if($write) @chmod($this->path(),0600);
        else $db->exec('PRAGMA query_only=ON');
        return $db;
    }
    private function fetch(PDO $db,string $key): array
    {
        $s=$db->prepare('SELECT revision,preferences FROM member_preferences WHERE account_key=?');
        $s->execute([$key]); $row=$s->fetch(PDO::FETCH_ASSOC);
        if(!$row)return ['revision'=>0,'preferences'=>self::DEFAULTS];
        $prefs=self::validate(json_decode((string)$row['preferences'],true,16,JSON_THROW_ON_ERROR));
        return ['revision'=>(int)$row['revision'],'preferences'=>$prefs];
    }
    public function read(string $key): array
    {
        if(!is_file($this->path()))return ['revision'=>0,'preferences'=>self::DEFAULTS];
        return $this->fetch($this->open(false),$key);
    }
    public function save(string $key,array $preferences,int $expectedRevision): array
    {
        $preferences=self::validate($preferences);
        if($expectedRevision<0)throw new InvalidArgumentException('Invalid revision.');
        $db=$this->open(true);
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS member_preferences (account_key TEXT PRIMARY KEY, revision INTEGER NOT NULL, preferences TEXT NOT NULL)');
            $current=$this->fetch($db,$key);
            if($current['revision']!==$expectedRevision)throw new RevisionConflict('Preferences changed in another session.');
            $revision=$expectedRevision+1;
            $s=$db->prepare('INSERT INTO member_preferences(account_key,revision,preferences) VALUES (?,?,?) ON CONFLICT(account_key) DO UPDATE SET revision=excluded.revision,preferences=excluded.preferences');
            $s->execute([$key,$revision,json_encode($preferences,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
            $db->exec('COMMIT');
            return ['revision'=>$revision,'preferences'=>$preferences];
        } catch(\Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
    }
}
