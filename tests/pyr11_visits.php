<?php
declare(strict_types=1);
// Real Store with only the filesystem bootstrap and username normalization stubbed.
namespace P2K\Shared {
    class FilesystemCache {static function ensureProtectedDirectory(string $r):void{if(!is_dir($r))mkdir($r,0700,true);}}
}
namespace P2K\TeamPoints\PersonalRecap {
    class Metrics {static function key(string $s):string{$s=strtolower(trim($s));if(!preg_match('/^[a-z0-9_-]{1,80}$/D',$s))throw new \InvalidArgumentException('Invalid username');return $s;}}
}
namespace {
    use P2K\TeamPoints\PersonalRecap\Store;
    require __DIR__.'/../server/team-points/src/PersonalRecap/Store.php';
    function check(bool $c,string $m):void{if(!$c)throw new \RuntimeException($m);}
    $dir=sys_get_temp_dir().'/pyr11-'.bin2hex(random_bytes(6));mkdir($dir,0700);
    $file=$dir.'/views.json';
    try{
        $old=['legacy'=>['views'=>7,'first'=>'old','last'=>'old-last'],
            'mixed'=>['views'=>10,'authenticated'=>6,'anonymous'=>4,'first'=>'mixed-first','last'=>'mixed-last']];
        file_put_contents($file,json_encode($old));$hash=hash_file('sha256',$file);
        $s=new Store($dir);$v=$s->views();
        check($v['legacy']['owner']===7&&$v['legacy']['historical_signed_in']===0,'Pre-PYR10 known owner');
        check($v['mixed']['owner']===0&&$v['mixed']['other_authenticated']===0&&$v['mixed']['historical_signed_in']===6&&$v['mixed']['anonymous']===4,'PYR10 unknown signed-in retained');
        check(hash_file('sha256',$file)===$hash,'Read does not migrate on disk');
        $s->record('MIXED',' mixed ');$s->record('mixed','SomeOther');$s->record('mixed','');
        $s->record('legacy');$s->record('fresh','fresh');$s->record('fresh','other');$s->record('fresh','');
        $v=$s->views();$m=$v['mixed'];
        check($m['views']===13&&$m['owner']===1&&$m['other_authenticated']===1&&$m['anonymous']===5&&$m['historical_signed_in']===6&&$m['authenticated']===8,'Three-way classification');
        check($m['first']==='mixed-first'&&$m['last']!=='mixed-last','Original first date retained');
        check($v['legacy']['owner']===8&&$v['legacy']['views']===8,'Legacy record preserved');
        check($v['fresh']['views']===3&&$v['fresh']['owner']===1&&$v['fresh']['other_authenticated']===1&&$v['fresh']['anonymous']===1&&$v['fresh']['historical_signed_in']===0,'Fresh counters');
        // Simulate older PYR10 writer after a rollback: combined authenticated and anonymous increments.
        $raw=json_decode(file_get_contents($file),true);$raw['mixed']['views']+=3;$raw['mixed']['authenticated']+=2;$raw['mixed']['anonymous']++;
        file_put_contents($file,json_encode($raw));$s->record('mixed','mixed');$m=$s->views()['mixed'];
        check($m['views']===17&&$m['owner']===2&&$m['other_authenticated']===1&&$m['anonymous']===6&&$m['historical_signed_in']===8,'Rollback preserves counts without attribution');
        foreach($s->views() as $r)check($r['views']===$r['owner']+$r['other_authenticated']+$r['anonymous']+$r['historical_signed_in']&&$r['authenticated']===$r['views']-$r['anonymous'],'All totals conserved');
        check(!str_contains(file_get_contents($file),'SomeOther')&&!str_contains(file_get_contents($file),'someother'),'No visitor identities stored');
        echo "PASS PYR11 owner/other/anonymous, pre-PYR10 and combined legacy history, read-only status, rollback, timestamps, totals, no visitor IDs\n";
    }finally{foreach(glob($dir.'/*')?:[] as $f)unlink($f);rmdir($dir);}
}
