<?php
declare(strict_types=1);
namespace P2K\Widgets;

use InvalidArgumentException;
use RuntimeException;

final class RevisionConflict extends RuntimeException {
    public function __construct(public readonly array $current) { parent::__construct('Widget settings changed in another session.'); }
}

/** Small, versioned, independent widget settings registry. No legacy data is changed. */
final class WidgetConfigStore {
    public const IDS = ['club-pulse','recruitment-radar','trophy-spotlight','rivalry-spotlight','club-progress','around-the-world','player-spotlight','tournament-winners','hall-of-fame','competition','administrator'];
    public const SCHEMA = 1;
    private string $path;
    private string $lock;

    public function __construct(private readonly string $root, private readonly bool $v3 = false) {
        $dir = rtrim($root, '/\\') . '/data/widgets';
        $name = $v3 ? 'config-v3' : 'config';
        $this->path = $dir . '/' . $name . '.json';
        $this->lock = $dir . '/' . $name . '.lock';
    }

    public static function defaults(string $id): array {
        if (!in_array($id, self::IDS, true)) throw new InvalidArgumentException('Unknown widget');
        $common = ['enabled'=>true, 'title'=>[
            'club-pulse'=>'Club Pulse', 'recruitment-radar'=>'Recruitment Radar',
            'trophy-spotlight'=>'Trophy Spotlight', 'rivalry-spotlight'=>'Rivalry Spotlight',
            'club-progress'=>'Grinding the leaderboard', 'around-the-world'=>'P2K Around the World',
            'player-spotlight'=>'Player Spotlight', 'tournament-winners'=>'Tournament Winners', 'hall-of-fame'=>'Hall of Fame', 'competition'=>'Competition', 'administrator'=>'Administrator'
        ][$id], 'theme'=>'auto'];
        return $common + match ($id) {
            'club-pulse'=>['period'=>'7d','showMembers'=>true],
            'recruitment-radar'=>['window'=>'48h','limit'=>4],
            'trophy-spotlight'=>['mode'=>'latest'],
            'rivalry-spotlight'=>['opponent'=>'','limit'=>6],
            'club-progress'=>['lowerReferencePoints'=>'','lowerReferenceLabel'=>'','upperReferencePoints'=>'','upperReferenceLabel'=>'','upperReferenceMode'=>'manual','lppmWindow'=>'90d','showTodayLine'=>false,'showPointsAxis'=>false,'showMonthlyAxis'=>false],
            'around-the-world'=>['metric'=>'matches','limit'=>8],
            'player-spotlight'=>['limit'=>5,'showArena'=>true,'showMedals'=>true],
            'tournament-winners'=>['medalPageSize'=>3],
            'hall-of-fame'=>['medalPageSize'=>3],
            'competition'=>[],
            'administrator'=>[],
        };
    }

    private static function scalarString(mixed $value, int $limit): string {
        if (!is_string($value) && !is_int($value) && !is_float($value)) throw new InvalidArgumentException('Invalid setting type');
        $text=trim((string)$value);
        if (strlen($text)>$limit || preg_match('/[\x00-\x1F\x7F]/', $text)) throw new InvalidArgumentException('Invalid widget text');
        return $text;
    }

    public static function normalize(string $id, mixed $raw): array {
        $settings=self::defaults($id);
        if (!is_array($raw)) throw new InvalidArgumentException('Settings must be an object');
        // Ignore unknown properties for forward-compatibility, but never persist them.
        foreach ($settings as $key=>$initial) {
            if (!array_key_exists($key,$raw)) continue;
            $value=$raw[$key];
            if (is_bool($initial)) {
                if (!is_bool($value)) throw new InvalidArgumentException($key . ' must be boolean');
                $settings[$key]=$value;
            } elseif (is_int($initial)) {
                if (!is_int($value) || $value<1 || $value>20) throw new InvalidArgumentException('Invalid widget limit');
                $settings[$key]=$value;
            } else {
                $settings[$key]=self::scalarString($value,$key==='title'?64:($key==='opponent'?160:(str_ends_with($key,'ReferenceLabel')?32:24)));
            }
        }
        // Migrate only the prior default label; retain user-customized titles.
        if ($id==='club-progress' && $settings['title']==='Club Progress') {
            $settings['title']='Grinding the leaderboard';
        }
        foreach (['theme'=>['dark','light','auto'],'period'=>['7d','30d','12m'],'window'=>['24h','48h','72h','7d'],'metric'=>['points','boards','matches','clubs'],'mode'=>['latest','random'],'upperReferenceMode'=>['manual','lppm'],'lppmWindow'=>['7d','30d','90d','6m']] as $key=>$options) {
            if (isset($settings[$key]) && !in_array($settings[$key],$options,true)) throw new InvalidArgumentException('Invalid '.$key.' option');
        }
        if ($id==='club-progress') {
            foreach (['lowerReferencePoints','upperReferencePoints'] as $field) {
                $value=(string)$settings[$field];
                if($value!=='' && (!preg_match('/^\\d{1,9}(?:\\.\\d{1,2})?$/D',$value) || (float)$value<=0)) {
                    throw new InvalidArgumentException($field.' must be a positive numeric score (up to 2 decimals).');
                }
            }
            foreach (['lowerReferenceLabel','upperReferenceLabel'] as $field) {
                if(strlen((string)$settings[$field])>32)throw new InvalidArgumentException($field.' is too long.');
            }
            if($settings['lowerReferencePoints']!=='' && $settings['upperReferencePoints']!==''
               && (float)$settings['lowerReferencePoints'] >= (float)$settings['upperReferencePoints']) {
                throw new InvalidArgumentException('Upper reference must be greater than lower reference.');
            }
        }
        if ($settings['title']==='') throw new InvalidArgumentException('Widget title is required');
        return $settings;
    }

    private function base(): array {
        return ['schemaVersion'=>self::SCHEMA,'revision'=>0,'updatedAt'=>null,'widgets'=>[]];
    }
    private function readUnlocked(): array {
        $data=$this->base();
        if (is_file($this->path)) {
            $raw=@file_get_contents($this->path);
            $json=$raw===false?null:json_decode($raw,true);
            if (!is_array($json)) throw new RuntimeException('Widget settings are unreadable; refusing to overwrite.');
            $data['revision']=max(0,(int)($json['revision']??0));
            $data['updatedAt']=$json['updatedAt']??null;
            $saved=is_array($json['widgets']??null)?$json['widgets']:[];
            foreach(self::IDS as $id){
                try {$data['widgets'][$id]=self::normalize($id,$saved[$id]??[]);}
                catch (InvalidArgumentException $e) { throw new RuntimeException('Invalid saved settings for '.$id.': '.$e->getMessage()); }
            }
        } else foreach (self::IDS as $id) $data['widgets'][$id]=self::defaults($id);
        return $data;
    }
    private function initialV3(): array {
        $seed = (new self($this->root))->readUnlocked();
        return ['widgets'=>$seed['widgets']] + $this->base();
    }

    public function read(): array {
        if (!$this->v3 || is_file($this->path)) return $this->readUnlocked();
        if (class_exists(\P2K\TeamPoints\PreviewIsolation::class) && \P2K\TeamPoints\PreviewIsolation::active()) {
            return $this->initialV3();
        }
        return $this->withLock(function (): array {
            if (is_file($this->path)) return $this->readUnlocked();
            $data = $this->initialV3();
            $this->writeUnlocked($data);
            return $data;
        });
    }

    public function get(string $id): array {
        if (!in_array($id,self::IDS,true)) throw new InvalidArgumentException('Unknown widget');
        return $this->read()['widgets'][$id];
    }

    public function save(string $id, array $settings, int $revision): array {
        $valid = self::normalize($id, $settings);
        return $this->withLock(function () use ($id, $valid, $revision): array {
            $data = $this->v3 && !is_file($this->path) ? $this->initialV3() : $this->readUnlocked();
            if ($data['revision'] !== $revision) throw new RevisionConflict($data);
            $data['widgets'][$id] = $valid;
            $data['revision']++;
            $data['updatedAt'] = gmdate('Y-m-d\TH:i:s\Z');
            $this->writeUnlocked($data);
            return $data;
        });
    }

    private function withLock(callable $callback): array {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir,0775,true) && !is_dir($dir)) throw new RuntimeException('Cannot create widget settings directory');
        $handle = @fopen($this->lock,'c+');
        if (!$handle) throw new RuntimeException('Cannot open widget settings lock');
        try {
            if (!flock($handle, LOCK_EX)) throw new RuntimeException('Cannot lock widget settings');
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function writeUnlocked(array $data): void {
        $dir = dirname($this->path);
        $json = json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $tmp = tempnam($dir,'.widgets.');
        if ($tmp === false) throw new RuntimeException('Cannot create widget settings temp file');
        try {
            if (file_put_contents($tmp,$json."\n") !== strlen($json)+1) throw new RuntimeException('Cannot write widget settings');
            @chmod($tmp,0640);
            if (is_file($this->path)) @copy($this->path,$this->path.'.bak');
            if (!rename($tmp,$this->path)) throw new RuntimeException('Cannot commit widget settings');
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
    }
}
