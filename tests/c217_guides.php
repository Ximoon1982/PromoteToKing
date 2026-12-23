<?php
declare(strict_types=1);
// Verify all real article cross-links, historical URL normalization and public/embedded boundaries.
$root=dirname(__DIR__);
function mustC(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function renderC(string $filename,array $query):string{
 $code='$_GET=json_decode($argv[1],true);$_SERVER["REQUEST_METHOD"]="GET";require $argv[2];';
 $p=proc_open([PHP_BINARY,'-r',$code,json_encode($query),$filename],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
 mustC(proc_close($p)===0&&$err==='','guide endpoint error '.$err);
 return $out;
}
function hrefsC(string $html):array{
 preg_match_all('~<a\b[^>]*>~i',$html,$matches);
 $links=[];
 foreach($matches[0] as $tag){
  preg_match('~\bhref="([^"]*)"~i',$tag,$m);if(!$m)continue;
  $links[]=[html_entity_decode($m[1],ENT_QUOTES|ENT_HTML5,'UTF-8'),$tag];
 }
 return $links;
}
$guides=['concept','welcome','dashboard','match-assistant','recruitment-alerts','points-ranks','achievements','team-matches','arenas-tournaments','hall-profile'];
foreach([false,true] as $embedded)foreach(array_merge([''],$guides) as $guide){
 $query=$guide===''?[]:['guide'=>$guide];if($embedded)$query['embed']='1';
 $html=renderC($root.'/api/guides/index.php',$query);
 mustC(str_contains($html,'class="guide-shell"'),'guide content missing');
 foreach(hrefsC($html) as [$href,$tag]){
  mustC(!str_starts_with($href,'/api/guides'),'old API guide link exposed');
  if(str_starts_with($href,'/guides/')){
   parse_str(parse_url($href,PHP_URL_QUERY)??'',$args);
   mustC(($embedded?($args['embed']??null)==='1':!isset($args['embed']))&&!preg_match('~\btarget\s*=~i',$tag),'guide link escaped view '.$tag);
   if(isset($args['guide']))mustC(in_array($args['guide'],$guides,true),'invalid guide');
  }elseif(str_starts_with($href,'#')){
   mustC(!preg_match('~\btarget\s*=~i',$tag),'TOC anchor escaped');
  }elseif($embedded){
   mustC(substr_count(strtolower($tag),'target=')===1&&str_contains($tag,'target="_blank"')&&str_contains($tag,'noopener'),'service destination not isolated '.$tag);
  }
 }
 if($guide==='match-assistant')mustC(str_contains($html,'href="/matchassistant/"'),'assistant standalone link not updated');
}
$tmp=sys_get_temp_dir().'/p2k-c-guides-'.bin2hex(random_bytes(5));
mkdir($tmp.'/api/guides',0700,true);mkdir($tmp.'/server/guides/src',0700,true);
try{
 copy($root.'/api/guides/index.php',$tmp.'/api/guides/index.php');
 file_put_contents($tmp.'/server/guides/src/dashboard.php','<article><a target="_blank" href="/api/guides/?guide=welcome#start" rel="noopener">old link</a><a href="/guides/?guide=concept&amp;embed=1" target="_top">canonical link</a><a href="/?ui=v3&amp;page=hall" target="_self">dashboard link</a><a href="#section">anchor</a></article>');
 foreach([false,true] as $embedded){
  $html=renderC($tmp.'/api/guides/index.php',['guide'=>'dashboard']+($embedded?['embed'=>'1']:[]));
  $suffix=$embedded?'&amp;embed=1':'';
  mustC(str_contains($html,'href="/guides/?guide=welcome'.$suffix.'#start"'),'historic cross-link not canonicalized');
  mustC(!preg_match('~<a[^>]*target=[^>]*href="/guides/\?guide=welcome~',$html),'historic target retained');
  mustC(str_contains($html,'href="/guides/?guide=concept'.$suffix.'"'),'duplicate embed or target');
  mustC(str_contains($html,'href="/app/?page=hall"'),'dashboard link not migrated');
 }
}finally{
 unlink($tmp.'/api/guides/index.php');unlink($tmp.'/server/guides/src/dashboard.php');
 rmdir($tmp.'/api/guides');rmdir($tmp.'/api');rmdir($tmp.'/server/guides/src');rmdir($tmp.'/server/guides');rmdir($tmp.'/server');rmdir($tmp);
}
echo "PASS C all ten real public/embedded guides, historic links, local anchors and standalone services\n";
