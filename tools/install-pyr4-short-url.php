<?php
declare(strict_types=1);
// CLI-only, opt-in stable-root route extension. Not part of Release Control's candidate payload.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
function pyr4_replace_once(string $s,string $a,string $b):string{
    if(substr_count($s,$a)!==1)throw new RuntimeException('Unexpected routing baseline or ambiguous anchor. No files changed.');
    return str_replace($a,$b,$s);
}
function pyr4_route_changes(array $old):array{
    if(substr_count($old['.htaccess'],"  RewriteBase /\n")!==1)throw new RuntimeException('Unexpected routing baseline or ambiguous anchor. No files changed.');
    $block=<<<'RULES'

  # BEGIN P2K RECAP2026 ROUTES
  # Resolve only the edition root or an exact username through the existing guarded routers.
  RewriteCond %{HTTP:Cookie} "(^|;[[:space:]]*)P2KRC_PREVIEW=" [NC]
  RewriteRule ^recap2026(?:/[A-Za-z0-9_-]{1,80})?/?$ /PreviewRouter.php [L]
  RewriteRule ^recap2026(?:/[A-Za-z0-9_-]{1,80})?/?$ /PublicRouter.php [L]
  # END P2K RECAP2026 ROUTES
RULES;
    $new=$old;
    if(!str_contains($old['.htaccess'],'# BEGIN P2K RECAP2026 ROUTES'))$new['.htaccess']=pyr4_replace_once($old['.htaccess'],"  RewriteBase /\n","  RewriteBase /\n".$block."\n");
    elseif(!str_contains($old['.htaccess'],$block))throw new RuntimeException('Existing short-route rules differ; no files changed.');
    $map="    // P2K RECAP2026: only an edition root or a username maps to the release-owned shell.\n    if (preg_match('~^/recap2026(?:/[A-Za-z0-9_-]{1,80})?/?$~D', \$decoded)) return 'assets/recap/index.html';\n";
    foreach(['PublicRouter.php','PreviewRouter.php'] as $name){
        if(!str_contains($old[$name],'// P2K RECAP2026:'))$new[$name]=pyr4_replace_once($old[$name],"    \$decoded = rawurldecode(\$pathPart);\n","    \$decoded = rawurldecode(\$pathPart);\n".$map);
        elseif(!str_contains($old[$name],$map))throw new RuntimeException('Existing short-route mapping differs; no files changed.');
    }
    return $new;
}
function pyr4_stage(string $path,string $content,int $mode):string{
    $temp=tempnam(dirname($path),'.pyr4-route-');if($temp===false)throw new RuntimeException('Could not stage '.$path);
    if(file_put_contents($temp,$content,LOCK_EX)!==strlen($content)||!chmod($temp,$mode)){@unlink($temp);throw new RuntimeException('Could not stage '.$path);}
    return $temp;
}
function pyr4_install(string $root,bool $apply):void{
    $root=realpath($root)?:throw new RuntimeException('Root missing.');
    if(!is_file($root.'/ReleaseControl.php')||!is_file($root.'/server/release-control/src/ReleaseSlotPolicy.php'))throw new RuntimeException('Not the P2K site root.');
    $paths=['.htaccess','PublicRouter.php','PreviewRouter.php'];$old=[];$modes=[];
    foreach($paths as $name){$p=$root.'/'.$name;if(!is_file($p)||is_link($p))throw new RuntimeException('Invalid route file: '.$name);$s=file_get_contents($p);if($s===false)throw new RuntimeException('Unable to read '.$name);$old[$name]=$s;$modes[$name]=fileperms($p)&0777;}
    $new=pyr4_route_changes($old);if($new===$old){echo "PASS: recap2026 routes already installed.\n";return;}
    $staged=[];$written=[];$backup=null;
    try{
        foreach($paths as $name){if($new[$name]===$old[$name])continue;$tmp=pyr4_stage($root.'/'.$name,$new[$name],$modes[$name]);$staged[$name]=$tmp;if(str_ends_with($name,'.php')){exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($tmp).' 2>&1',$out,$code);if($code!==0)throw new RuntimeException('PHP lint failed: '.implode("\n",$out));}}
        if(!$apply){echo "PASS: route anchors and PHP syntax validated; no changes made.\n";return;}
        $backup=$root.'/data/runtime-v280/release-control/pyr4-routing-backup-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));if(!mkdir($backup,0700,true))throw new RuntimeException('Backup directory unavailable.');
        foreach($paths as $name)if(file_put_contents($backup.'/'.$name,$old[$name],LOCK_EX)!==strlen($old[$name]))throw new RuntimeException('Backup failed.');
        // Router mappings first; Apache rules last, so new URLs cannot reach an old mapper.
        foreach(['PublicRouter.php','PreviewRouter.php','.htaccess'] as $name){if(!isset($staged[$name]))continue;if(file_get_contents($root.'/'.$name)!==$old[$name])throw new RuntimeException('Concurrent routing edit detected.');if(!rename($staged[$name],$root.'/'.$name))throw new RuntimeException('Atomic replacement failed.');$written[]=$name;unset($staged[$name]);}
        echo "PASS: short URLs enabled. Backups: $backup\n";
    }catch(Throwable $e){foreach(array_reverse($written) as $name){$tmp=pyr4_stage($root.'/'.$name,$old[$name],$modes[$name]);if(!rename($tmp,$root.'/'.$name))fwrite(STDERR,"Restore manually from $backup/$name\n");}throw $e;}
    finally{foreach($staged as $tmp)@unlink($tmp);}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){try{$mode=$argv[1]??'';if(!in_array($mode,['--check','--apply'],true)||!isset($argv[2]))throw new InvalidArgumentException('Usage: php install-pyr4-short-url.php --check|--apply SITE_ROOT');pyr4_install($argv[2],$mode==='--apply');}catch(Throwable $e){fwrite(STDERR,'FAIL: '.$e->getMessage().PHP_EOL);exit(1);}}
