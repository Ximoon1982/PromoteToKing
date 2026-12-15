<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,MessageRenderer,MessageImages,VerificationTransport};
require dirname(__DIR__).'/server/emailalerts/src/Registry.php';
require dirname(__DIR__).'/server/emailalerts/src/MessageImages.php';
require dirname(__DIR__).'/server/emailalerts/src/VerificationTransport.php';
function mustI(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL images '.$why);}
function cleanI(string $p):void{if(is_dir($p)&&!is_link($p)){foreach(array_diff(scandir($p),['.','..']) as $n)cleanI($p.'/'.$n);rmdir($p);}else unlink($p);}
$tmp=sys_get_temp_dir().'/pra-images-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
    $root=$tmp.'/web';Registry::initialize($root);
    $raw=base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGP8nyfHQApgIkn1qIZRDUNKAwDrxwGr9euF3AAAAABJRU5ErkJggg==',true);
    $png=MessageImages::normalize($raw);
    mustI(is_string($png)&&MessageImages::type($png)==='image/png','normalized compatible PNG');
    mustI(MessageImages::normalize('<svg xmlns="http://www.w3.org/2000/svg"/>')===null&&MessageImages::normalize(str_repeat('x',524289))===null&&MessageImages::type(substr($raw,0,-12))===null,'unsupported, oversized and truncated rejected');
    $dir=Registry::privateRoot($root).'/message-images-v1';mkdir($dir,0700);
    $url='https://images.chesscomfiles.com/fixture.png';$other='https://images.chess.com/fixture.png';
    foreach([$url,$other] as $u){$f=$dir.'/'.hash('sha256',$u).'.img';file_put_contents($f,$png);chmod($f,0600);}
    $logos=[900=>$url,901=>$other,902=>'https://images.chesscomfiles.com/missing.png',903=>'https://images.chesscomfiles.com.evil.test/fixture.png'];
    [$usable,$images]=MessageImages::prepare($root,$logos,microtime(true),false);
    mustI(array_keys($usable)===[900,901]&&count($images)===2,'bounded cache-only preview, no missing/unsafe URL');
    $m=[['matchId'=>'900','name'=>'Fixture one'],['matchId'=>'901','name'=>'Fixture two'],['matchId'=>'902','name'=>'Fixture no logo']];
    $message=MessageRenderer::render('critical','fixture',$m,'',$usable,null,false);
    $embedded=MessageImages::embed($message,$images);$preview=MessageImages::preview($message,$images);
    mustI(count($embedded['inline_images'])===1&&substr_count($embedded['html'],'src="cid:')===2&&!str_contains($embedded['html'],'https://images.chess'),'identical bytes deduplicated and no external image sources');
    mustI(substr_count($preview['html'],'src="data:image/png;base64,')===2&&!str_contains($preview['html'],'cid:'),'browser preview resolves same cached bytes');
    $browser=MessageImages::renderPreview($root,'critical','fixture',$m,'',$logos);
    mustI(str_contains($browser['html'],'src="'.MessageRenderer::LOGO.'"')&&substr_count($browser['html'],'src="data:image/png;base64,')===2&&str_contains($browser['html'],'src="https://images.chesscomfiles.com/missing.png"'),'browser uses brand fallback, cached bytes and approved cold-cache fallback');
    $coldRoot=$tmp.'/cold';mkdir($coldRoot,0700);
    $cold=MessageImages::renderPreview($coldRoot,'critical','fixture',array_merge($m,[['matchId'=>'903','name'=>'Unsafe fixture']]),'',$logos);
    mustI(str_contains($cold['html'],'src="'.MessageRenderer::LOGO.'"')&&str_contains($cold['html'],'src="'.$url.'"')&&!str_contains($cold['html'],'evil.test')&&!str_contains($cold['html'],'cid:')&&!isset($cold['inline_images']),'cold browser preview stays read-only and excludes unsafe sources');
    mustI(!is_dir(Registry::privateRoot($coldRoot).'/message-images-v1'),'preview never creates image cache');
    $mime=VerificationTransport::mime('sender@example.invalid','recipient@example.invalid',$embedded);
    mustI(str_contains($mime,'multipart/related; type="text/html"')&&str_contains($mime,'Content-Disposition: inline; filename="club-logo.png"')&&substr_count($mime,'Content-ID: <')===1,'related MIME attaches one compatible image');
    $plain=MessageRenderer::render('critical','fixture',$m,'',[],null,false);
    mustI(!str_contains($plain['html'],'<img')&&str_contains($plain['html'],'Fixture no logo')&&!str_contains(VerificationTransport::mime('sender@example.invalid','recipient@example.invalid',$plain),'multipart/related'),'text fallback remains readable');
    $bad=$embedded;$cid=array_key_first($bad['inline_images']);$bad['inline_images'][$cid]['bytes']='invalid';
    try{VerificationTransport::mime('sender@example.invalid','recipient@example.invalid',$bad);throw new LogicException('invalid part accepted');}catch(RuntimeException){}
    echo "PASS F refinement image normalization, cache-only preview, CID dedupe, MIME and safe no-image fallback\n";
}finally{cleanI($tmp);}
