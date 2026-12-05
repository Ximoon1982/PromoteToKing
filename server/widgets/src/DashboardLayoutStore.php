<?php
declare(strict_types=1);

namespace P2K\Widgets;

use InvalidArgumentException;
use RuntimeException;

final class DashboardLayoutConflict extends RuntimeException {}

/** Per-member UI v3 dashboard arrangement, independent of shared widget settings. */
final class DashboardLayoutStore {
    private const SCHEMA = 1;
    private const COLUMNS = 8;
    private const MAX_ROWS = 200;
    private const FLEXIBLE = ['arena-showcase','league-daily-matches','friendly-daily-matches'];
    private const SIZES = [
        'profile'=>['3x4','3x3','3x2','2x3'],
        'hall-of-fame'=>['2x3','2x4'],
        'trophy-spotlight'=>['2x2','2x3','2x4','4x3'],
        'club-progress'=>['2x2','3x3'],
        'achievements'=>['3x1','3x2'],
        'club-pulse'=>['2x2'],
        'player-daily-points'=>['1x1','2x2','3x2'],
        'player-live-points'=>['1x1','2x2','3x2'],
        'latest-achievement'=>['1x1','2x2','3x2'],
        'recruitment-radar'=>['2x5','3x5'],
        'rivalry-spotlight'=>['2x4','3x4'],
        'around-the-world'=>['2x6','3x6'],
        'player-spotlight'=>['2x6','3x6'],
        'tournament-winners'=>['2x8','3x8'],
        'competition'=>['2x4','3x4'],
        'administrator'=>['2x6','3x6'],
    ];

    public function __construct(private readonly string $root) {}

    public function read(string $username): array {
        [$path,$lock] = $this->paths($username);
        return $this->locked($lock, function () use ($path,$username): array {
            if (!is_file($path)) return ['revision'=>0,'updatedAt'=>null,'layout'=>null,'username'=>strtolower(trim($username))];
            $raw = @file_get_contents($path);
            $data = $raw === false ? null : json_decode($raw,true);
            if (!is_array($data) || (int)($data['schemaVersion']??0) !== self::SCHEMA) {
                throw new RuntimeException('Saved dashboard layout is unreadable.');
            }
            return [
                'revision'=>max(0,(int)($data['revision']??0)),
                'updatedAt'=>$data['updatedAt']??null,
                'layout'=>$this->normalize($data['layout']??null, true),
                'username'=>strtolower(trim($username)),
            ];
        });
    }

    public function save(string $username, mixed $rawLayout, int $expectedRevision): array {
        $layout=$this->normalize($rawLayout);
        [$path,$lock] = $this->paths($username);
        return $this->locked($lock, function () use ($path,$username,$layout,$expectedRevision): array {
            $currentRevision=0;
            if (is_file($path)) {
                $raw=@file_get_contents($path);
                $data=$raw===false?null:json_decode($raw,true);
                if (!is_array($data) || (int)($data['schemaVersion']??0)!==self::SCHEMA) throw new RuntimeException('Saved dashboard layout is unreadable.');
                $currentRevision=max(0,(int)($data['revision']??0));
            }
            if ($currentRevision!==$expectedRevision) throw new DashboardLayoutConflict('Dashboard layout changed in another session. Reload before saving.');
            $saved=[
                'schemaVersion'=>self::SCHEMA,
                'revision'=>$currentRevision+1,
                'updatedAt'=>gmdate('Y-m-d\TH:i:s\Z'),
                'username'=>strtolower(trim($username)),
                'layout'=>$layout,
            ];
            $json=json_encode($saved,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $tmp=$path.'.'.bin2hex(random_bytes(6)).'.tmp';
            if (@file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)) { @unlink($tmp); throw new RuntimeException('Unable to write dashboard layout.'); }
            @chmod($tmp,0600);
            if (!@rename($tmp,$path)) { @unlink($tmp); throw new RuntimeException('Unable to publish dashboard layout.'); }
            @chmod($path,0600);
            return ['revision'=>$saved['revision'],'updatedAt'=>$saved['updatedAt'],'layout'=>$layout,'username'=>$saved['username']];
        });
    }

    private function normalize(mixed $raw, bool $migrateSaved = false): array {
        if (!is_array($raw) || count($raw)>count(self::SIZES)+count(self::FLEXIBLE)) throw new InvalidArgumentException('Invalid dashboard layout.');
        $placements=[];$seen=[];$legacyChallengeIndex=null;
        foreach ($raw as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Invalid dashboard tile.');
            $key=trim((string)($item['key']??''));$size=trim((string)($item['size']??''));
            if($key==='player-daily-points'||$key==='player-live-points')$size=['2x3'=>'2x2','3x3'=>'3x2'][$size]??$size;
            $legacyChallenge = $migrateSaved && $key === 'achievements' && in_array($size, ['2x2','2x3'], true);
            if (isset($seen[$key]) || (!isset(self::SIZES[$key]) && !in_array($key,self::FLEXIBLE,true))) throw new InvalidArgumentException('Unknown or duplicate dashboard tile.');
            if (in_array($key,self::FLEXIBLE,true)) {
                if (!preg_match('/^(\d+)x(\d+)$/D',$size,$m) || (int)$m[1]<1 || (int)$m[1]>self::COLUMNS || (int)$m[2]<1 || (int)$m[2]>self::MAX_ROWS) throw new InvalidArgumentException('Invalid event tile size.');
            } elseif (!$legacyChallenge && !in_array($size,self::SIZES[$key],true)) throw new InvalidArgumentException('Invalid dashboard tile size.');
            $x=filter_var($item['x']??null,FILTER_VALIDATE_INT);$y=filter_var($item['y']??null,FILTER_VALIDATE_INT);
            if ($x===false||$y===false||$x<0||$y<0||$y>self::MAX_ROWS) throw new InvalidArgumentException('Invalid dashboard tile position.');
            [$width,$height]=array_map('intval',explode('x',$size));
            if ($x+$width>self::COLUMNS||$y+$height>self::MAX_ROWS) throw new InvalidArgumentException('Dashboard tile is outside the grid.');
            foreach ($placements as $other) {
                [$ow,$oh]=array_map('intval',explode('x',$other['size']));
                if (!($x+$width<=$other['x']||$other['x']+$ow<=$x||$y+$height<=$other['y']||$other['y']+$oh<=$y)) throw new InvalidArgumentException('Dashboard tiles cannot overlap.');
            }
            $seen[$key]=true;
            if ($legacyChallenge) $legacyChallengeIndex = count($placements);
            $placements[]=['key'=>$key,'size'=>$size,'x'=>$x,'y'=>$y];
        }
        if ($legacyChallengeIndex !== null) {
            $legacy = $placements[$legacyChallengeIndex];
            $occupied = [];
            foreach ($placements as $index => $tile) {
                if ($index === $legacyChallengeIndex) continue;
                [$width, $height] = array_map('intval', explode('x', $tile['size']));
                for ($y = $tile['y']; $y < $tile['y'] + $height; $y++) {
                    for ($x = $tile['x']; $x < $tile['x'] + $width; $x++) $occupied[$y][$x] = true;
                }
            }

            // Preserve the saved anchor if a supported size fits there.
            for ($offset = -1; $offset < self::MAX_ROWS * self::COLUMNS; $offset++) {
                $x = $offset < 0 ? $legacy['x'] : $offset % self::COLUMNS;
                $y = $offset < 0 ? $legacy['y'] : intdiv($offset, self::COLUMNS);
                if ($x + 3 > self::COLUMNS || isset($occupied[$y][$x]) ||
                    isset($occupied[$y][$x + 1]) || isset($occupied[$y][$x + 2])) continue;
                $canUseTwoRows = $y + 1 < self::MAX_ROWS &&
                    !isset($occupied[$y + 1][$x]) && !isset($occupied[$y + 1][$x + 1]) &&
                    !isset($occupied[$y + 1][$x + 2]);
                $placements[$legacyChallengeIndex] = [
                    'key'=>'achievements', 'size'=>$canUseTwoRows ? '3x2' : '3x1', 'x'=>$x, 'y'=>$y,
                ];
                return $placements;
            }

            // A completely packed older layout has no room for the wider widget.
            array_splice($placements, $legacyChallengeIndex, 1);
        }
        return $placements;
    }

    private function paths(string $username): array {
        $username=strtolower(trim($username));
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D',$username)) throw new InvalidArgumentException('Invalid authenticated username.');
        $dir=rtrim($this->root,'/\\').'/data/user-settings/dashboard-v3';
        if (!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir)) throw new RuntimeException('Unable to prepare dashboard settings storage.');
        @chmod($dir,0700);
        $name=hash('sha256',$username);
        return [$dir.'/'.$name.'.json',$dir.'/'.$name.'.lock'];
    }

    private function locked(string $path, callable $callback): mixed {
        $handle=@fopen($path,'c+');
        if ($handle===false) throw new RuntimeException('Unable to open dashboard settings lock.');
        try { if (!flock($handle,LOCK_EX)) throw new RuntimeException('Unable to lock dashboard settings.'); return $callback(); }
        finally { flock($handle,LOCK_UN); fclose($handle); }
    }
}
