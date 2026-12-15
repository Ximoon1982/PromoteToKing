<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
require_once __DIR__.'/MessageRenderer.php';

/** Optional public club image bytes, not recipient data. Static HTTPS CDN
 * only, never a Chess.com API call. A cache miss must not block email. */
final class MessageImages
{
    public const MAX_INPUT=524288, MAX_PART=49152, MAX_PARTS=12, MAX_CACHE=256;
    private const SUCCESS_AGE=604800, FAILURE_AGE=21600;
    private static function url(string $url):bool
    {return preg_match('~\Ahttps://(?:images\.chesscomfiles\.com|images\.chess\.com)/[^\x00-\x20\x7f\\\\#]{1,2048}\z~iD',$url)===1;}
    public static function type(string $bytes):?string
    {
        if($bytes===''||strlen($bytes)>self::MAX_PART)return null;
        $i=@getimagesizefromstring($bytes);
        if(!$i||$i[0]<1||$i[1]<1||$i[0]>256||$i[1]>256)return null;
        return match($i[2]){
            IMAGETYPE_PNG=>str_ends_with($bytes,"\x00\x00\x00\x00IEND\xae\x42\x60\x82")?'image/png':null,
            IMAGETYPE_JPEG=>str_ends_with($bytes,"\xff\xd9")?'image/jpeg':null,
            default=>null};
    }
    public static function normalize(string $bytes):?string
    {
        if($bytes===''||strlen($bytes)>self::MAX_INPUT)return null;
        $i=@getimagesizefromstring($bytes);
        if(!$i||$i[0]<1||$i[1]<1||$i[0]>1024||$i[1]>1024||!in_array($i[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG,IMAGETYPE_GIF,IMAGETYPE_WEBP],true))return null;
        if(!function_exists('imagecreatefromstring'))return self::type($bytes)!==null?$bytes:null;
        $src=@imagecreatefromstring($bytes);if(!$src)return null;
        $dst=imagecreatetruecolor(88,88);if(!$dst){imagedestroy($src);return null;}
        try{
            imagealphablending($dst,false);imagesavealpha($dst,true);
            imagefill($dst,0,0,imagecolorallocatealpha($dst,0,0,0,127));
            $scale=88/max($i[0],$i[1]);$w=max(1,(int)round($i[0]*$scale));$h=max(1,(int)round($i[1]*$scale));
            if(!imagecopyresampled($dst,$src,intdiv(88-$w,2),intdiv(88-$h,2),0,0,$w,$h,$i[0],$i[1]))return null;
            ob_start();try{$ok=imagepng($dst,null,6);$out=ob_get_contents();}finally{ob_end_clean();}
            return $ok&&is_string($out)&&self::type($out)==='image/png'?$out:null;
        }finally{imagedestroy($src);imagedestroy($dst);}
    }
    private static function directory(string $root,bool $write):?string
    {
        $dir=Registry::privateRoot($root).'/message-images-v1';
        if($write&&!is_dir($dir)&&!is_link($dir))@mkdir($dir,0700);
        clearstatcache(true,$dir);
        return !is_link($dir)&&is_dir($dir)&&(fileperms($dir)&0777)===0700?$dir:null;
    }
    private static function path(string $dir,string $url):string{return $dir.'/'.hash('sha256',$url).'.img';}
    /** null = miss, empty = recent negative result, nonempty = validated bytes. */
    private static function cached(string $dir,string $url,int $now):?string
    {
        $path=self::path($dir,$url);clearstatcache(true,$path);
        if(is_link($path)||!is_file($path)||(fileperms($path)&0777)!==0600)return null;
        $size=filesize($path);$mtime=filemtime($path);
        if($size===false||$mtime===false||$size>self::MAX_PART||$mtime>$now+60||$mtime<=$now-($size===0?self::FAILURE_AGE:self::SUCCESS_AGE))return null;
        if($size===0)return '';
        $bytes=@file_get_contents($path,false,null,0,self::MAX_PART+1);
        return is_string($bytes)&&self::type($bytes)!==null?$bytes:null;
    }
    private static function save(string $dir,string $url,string $bytes):void
    {
        if(PHP_SAPI!=='cli')return;
        $lockPath=$dir.'/cache.lock';if(is_link($lockPath))return;
        $old=umask(0077);$lock=null;
        try{
            $lock=@fopen($lockPath,'c+b');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))return;
            $path=self::path($dir,$url);$files=[];
            foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $f){
                if(!$f->isLink()&&$f->isFile()&&preg_match('/^[a-f0-9]{64}\.img$/D',$f->getFilename())&&$f->getPathname()!==$path)$files[$f->getPathname()]=$f->getMTime();
            }
            asort($files,SORT_NUMERIC);
            while(count($files)>=self::MAX_CACHE){$p=array_key_first($files);if(!@unlink($p))return;unset($files[$p]);}
            $tmp=$dir.'/cache.tmp';if(is_link($tmp))return;
            if(@file_put_contents($tmp,$bytes)===strlen($bytes)){@chmod($tmp,0600);@rename($tmp,$path);}
            if(is_file($tmp))@unlink($tmp);
        }finally{if(is_resource($lock))fclose($lock);umask($old);}
    }
    private static function download(string $url,float $deadline):?string
    {
        if(PHP_SAPI!=='cli'||!self::url($url)||!function_exists('curl_init'))return null;
        $ms=min(900,(int)(($deadline-microtime(true))*1000));if($ms<150)return null;
        $ch=curl_init($url);if($ch===false)return null;$bytes='';
        try{
            curl_setopt_array($ch,[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROXY=>'',CURLOPT_CONNECTTIMEOUT_MS=>min(500,$ms),CURLOPT_TIMEOUT_MS=>$ms,CURLOPT_NOSIGNAL=>true,CURLOPT_USERAGENT=>'PromoteToKing-EmailImages/1',CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$bytes):int{if(strlen($bytes)+strlen($chunk)>self::MAX_INPUT)return 0;$bytes.=$chunk;return strlen($chunk);}]);
            return curl_exec($ch)!==false&&curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200?self::normalize($bytes):null;
        }finally{curl_close($ch);}
    }
    /** Returns only attachable logos. Own logo can also be embedded from
     * existing physical branding. Web preview is cache-only. */
    public static function prepare(string $root,array $logos,float $deadline,bool $acquire=true):array
    {
        $usable=[];$images=[];$seen=[];$requests=0;
        try{
            $brand=$root.'/assets/images/p2k-logo.jpg';
            if(is_file($brand)&&filesize($brand)<=self::MAX_INPUT){$raw=@file_get_contents($brand,false,null,0,self::MAX_INPUT+1);if(is_string($raw)&&($png=self::normalize($raw))!==null)$images[MessageRenderer::LOGO]=$png;}
            $write=$acquire&&PHP_SAPI==='cli';
            $dir=self::directory($root,$write);
            if($dir===null)return [$usable,$images];
            foreach($logos as $id=>$url){
                if(!is_string($url)||!self::url($url))continue;
                if(!array_key_exists($url,$seen)){
                    if(count($images)>=self::MAX_PARTS)continue;
                    $bytes=self::cached($dir,$url,time());
                    if($bytes===null&&$write&&function_exists('curl_init')&&$requests<6&&microtime(true)+.15<$deadline){
                        $requests++;$bytes=self::download($url,$deadline)??'';self::save($dir,$url,$bytes);
                    }
                    $seen[$url]=$bytes;
                    if(is_string($bytes)&&$bytes!=='')$images[$url]=$bytes;
                }
                if(isset($images[$url]))$usable[$id]=$url;
            }
        }catch(\Throwable){} // Optional images never suppress the message.
        return [$usable,$images];
    }
    /** Pure HTML transformation; deduplicates bytes, with no external image
     * URLs in live messages. Verification MIME stays unchanged. */
    public static function embed(array $message,array $images):array
    {
        $parts=[];
        foreach($images as $url=>$bytes){
            if(!is_string($bytes)||($type=self::type($bytes))===null)continue;
            $source='src="'.htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"';
            if(!str_contains($message['html'],$source))continue;
            $cid=hash('sha256',$bytes).'@images.promotetoking.org';
            if(!isset($parts[$cid])&&count($parts)>=self::MAX_PARTS)continue;
            $message['html']=str_replace($source,'src="cid:'.$cid.'"',$message['html']);
            $parts[$cid]=['type'=>$type,'bytes'=>$bytes];
        }
        if($parts)$message['inline_images']=$parts;
        return $message;
    }
    /** Browser-only rendering: prefer cached bytes, fall back to approved
     * public logos without server acquisition. Never use for transport. */
    public static function renderPreview(string $root,string $kind,string $username,array $matches,string $note,array $logos):array
    {
        $logos=array_filter($logos,static fn($url)=>is_string($url)&&self::url($url)&&MessageRenderer::logo($url)!=='');
        [, $images]=self::prepare($root,$logos,microtime(true),false);
        return self::preview(MessageRenderer::render($kind,$username,$matches,$note,$logos,null,true),$images);
    }
    /** Browser preview resolves the same available local bytes, not CIDs. */
    public static function preview(array $message,array $images):array
    {
        foreach($images as $url=>$bytes){
            if(($type=self::type($bytes))===null)continue;
            $source='src="'.htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"';
            $message['html']=str_replace($source,'src="data:'.$type.';base64,'.base64_encode($bytes).'"',$message['html']);
        }
        return $message;
    }
}
