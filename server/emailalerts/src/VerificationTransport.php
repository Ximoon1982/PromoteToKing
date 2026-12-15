<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use RuntimeException;

/** Redacted provider rate/quota signal; never retain raw SMTP responses. */
final class SmtpQuotaException extends RuntimeException {}

/** Operator-provisioned SMTP. No credentials in the repository, web response or log. */
final class VerificationTransport
{
    public static function config(string $webRoot):?array
    {
        $dir=Registry::privateRoot($webRoot).'/transport';$path=$dir.'/smtp.json';
        if(!is_dir($dir)&&!file_exists($path))return null;
        if(is_link($dir)||!is_dir($dir)||(fileperms($dir)&0777)!==0700||is_link($path)||!is_file($path)||(fileperms($path)&0777)!==0600||filesize($path)>16384)throw new RuntimeException('Unsafe private SMTP configuration.');
        $cfg=json_decode((string)file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
        if(!is_array($cfg))throw new RuntimeException('Invalid SMTP configuration.');
        return self::validate($cfg);
    }
    public static function validate(array $c):array
    {
        foreach(['host','username','password','from','security'] as $k)if(!is_string($c[$k]??null)||$c[$k]===''||strlen($c[$k])>1024||preg_match('/[\x00-\x1f\x7f]/',$c[$k]))throw new RuntimeException('Invalid SMTP configuration.');
        if(!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/Di',$c['host'])||filter_var($c['host'],FILTER_VALIDATE_IP))throw new RuntimeException('Invalid SMTP host.');
        if(!in_array([$c['security'],$c['port']??null],[['tls',465],['starttls',587]],true)||!self::address($c['from']))throw new RuntimeException('Invalid SMTP configuration.');
        $c['verification_enabled']=($c['verification_enabled']??false)===true;
        $limit=$c['hourly_attempt_limit']??24;
        if(!is_int($limit)||$limit<1||$limit>40)throw new RuntimeException('Invalid SMTP hourly attempt limit.');
        $c['hourly_attempt_limit']=$limit;
        return $c;
    }
    public static function ready(string $webRoot):string
    {
        try{$c=self::config($webRoot);return !$c?'Not configured':($c['verification_enabled']?'Ready — manual pilot only':'Configured — verification paused');}
        catch(\Throwable){return 'Invalid configuration or permissions';}
    }
    private static function address(string $v):bool
    {return strlen($v)<=254&&!preg_match('/[^\x21-\x7e]|[<>]/',$v)&&filter_var($v,FILTER_VALIDATE_EMAIL)!==false;}
    public static function message(string $username,string $token):array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new RuntimeException('Invalid verification code.');
        $url='https://www.promotetoking.org/emailalerts/?verify=1#verify='.$token;
        $text="Hello {$username}!\n\nYou requested email verification for Promote to King recruitment alerts.\nOpen this link to verify your address. If needed, sign in with Chess.com to complete verification:\n{$url}\n\nIf needed, paste this code on the subscription page:\n{$token}\n\nThe code expires in 24 hours and can be used once. If you did not request this, ignore this message. No recruitment emails are enabled yet.\n";
        $html='<html><body style="font:16px Arial,sans-serif;color:#142437"><h1>Promote to King</h1><p>Hello '.htmlspecialchars($username,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'!</p><p>You requested email verification for recruitment alerts. Open the link to verify your address. If needed, sign in with Chess.com to complete verification.</p><p><a href="'.$url.'">Verify email address</a></p><p>If needed, paste this code on the subscription page:</p><p style="word-break:break-all">'.$token.'</p><p>The code expires in 24 hours and can be used once. If you did not request this, ignore this message. No recruitment emails are enabled yet.</p></body></html>';
        return ['subject'=>'Promote to King — verify your email address','text'=>$text,'html'=>$html];
    }
    public static function mime(string $from,string $to,array $message):string
    {
        if(!self::address($from)||!self::address($to)||!is_string($message['subject']??null)||preg_match('/[\x00-\x1f\x7f]/',$message['subject']))throw new RuntimeException('Invalid message envelope.');
        $boundary='p2k_'.bin2hex(random_bytes(16));
        $head=['Date: '.gmdate('D, d M Y H:i:s').' +0000','From: Promote to King <'.$from.'>','To: <'.$to.'>','Subject: =?UTF-8?B?'.base64_encode($message['subject']).'?=','Message-ID: <'.bin2hex(random_bytes(16)).'@promotetoking.org>','MIME-Version: 1.0','Content-Type: multipart/alternative; boundary="'.$boundary.'"'];
        $out=implode("\r\n",$head)."\r\n\r\n";
        $encode=static fn(string $bytes):string=>chunk_split(base64_encode($bytes),76,"\r\n");
        $out.='--'.$boundary."\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".$encode($message['text']);
        $parts=$message['inline_images']??[];
        if(!$parts){
            $out.='--'.$boundary."\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".$encode($message['html']);
        }else{
            require_once __DIR__.'/MessageImages.php';
            if(!is_array($parts)||count($parts)>MessageImages::MAX_PARTS)throw new RuntimeException('Invalid inline image count.');
            $related='p2k_related_'.bin2hex(random_bytes(16));
            $out.='--'.$boundary."\r\nContent-Type: multipart/related; type=\"text/html\"; boundary=\"".$related."\"\r\n\r\n";
            $out.='--'.$related."\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".$encode($message['html']);
            foreach($parts as $cid=>$part){
                $bytes=$part['bytes']??null;$type=$part['type']??null;
                if(!is_string($bytes)||!is_string($type)||MessageImages::type($bytes)!==$type||$cid!==hash('sha256',$bytes).'@images.promotetoking.org'||!str_contains($message['html'],'src="cid:'.$cid.'"'))throw new RuntimeException('Invalid inline image.');
                $ext=$type==='image/png'?'png':'jpg';
                $out.='--'.$related."\r\nContent-Type: ".$type."\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <".$cid.">\r\nContent-Disposition: inline; filename=\"club-logo.".$ext."\"\r\n\r\n".$encode($bytes);
            }
            $out.='--'.$related."--\r\n";
        }
        return $out.'--'.$boundary."--\r\n";
    }
    /** Single message, TLS certificate/hostname verified, no plaintext fallback.
     * Only success after final SMTP 250 is recorded; no automatic retry. */
    public static function send(array $cfg,string $to,array $message,callable $stillCurrent,?float $hardDeadline=null):void
    {
        self::transmit($cfg,$to,$message,$stillCurrent,$hardDeadline,true);
    }
    /** Independent recruitment permission is checked by the live sender callback.
     * The verification switch is deliberately not the recruitment switch. */
    public static function sendRecruitment(array $cfg,string $to,array $message,callable $stillCurrent,?float $hardDeadline=null):void
    {
        self::transmit($cfg,$to,$message,$stillCurrent,$hardDeadline,false);
    }
    private static function transmit(array $cfg,string $to,array $message,callable $stillCurrent,?float $hardDeadline,bool $verification):void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('SMTP transport requires CLI.');
        $cfg=self::validate($cfg);if(($verification&&!$cfg['verification_enabled'])||!self::address($to))throw new RuntimeException('SMTP transport disabled.');
        $data=self::mime($cfg['from'],$to,$message);$deadline=min($hardDeadline??INF,microtime(true)+18);
        $connectTimeout=min(5.0,$deadline-microtime(true));if($connectTimeout<0.25)throw new RuntimeException('SMTP deadline exceeded.');
        $ctx=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$cfg['host'],'SNI_enabled'=>true,'allow_self_signed'=>false,'crypto_method'=>STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT|STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT]]);
        $scheme=$cfg['security']==='tls'?'tls':'tcp';
        $socket=@stream_socket_client($scheme.'://'.$cfg['host'].':'.$cfg['port'],$errno,$error,$connectTimeout,STREAM_CLIENT_CONNECT,$ctx);
        if(!$socket)throw new RuntimeException('SMTP connection not confirmed.');
        try{
            $timeout=static function()use($socket,$deadline):void{$remaining=$deadline-microtime(true);if($remaining<=0)throw new RuntimeException('SMTP deadline exceeded.');$s=min(5,$remaining);stream_set_timeout($socket,(int)$s,(int)(($s-(int)$s)*1000000));};
            $read=static function(array $codes)use($socket,$timeout):string{
                $out='';$code=null;
                for($i=0;$i<40;$i++){
                    $timeout();$line=@fgets($socket,2048);
                    if(!is_string($line)||!str_ends_with($line,"\n")||!preg_match('/^(\d{3})([ -])([^\r\n]*)\r?\n$/D',$line,$m))throw new RuntimeException('SMTP response not confirmed.');
                    if($code!==null&&$code!==(int)$m[1])throw new RuntimeException('Invalid SMTP response.');
                    $code=(int)$m[1];$out.=$m[3]."\n";
                    if($m[2]===' '){
                        if(!in_array($code,$codes,true)){
                            if(in_array($code,[421,452,454],true)||preg_match('/\b(?:quota|rate[ -]limit|send(?:ing)?[ -]limit|too many (?:messages|emails|recipients)|hourly limit)\b/i',$out))throw new SmtpQuotaException('SMTP capacity temporarily unavailable.');
                            throw new RuntimeException('SMTP command not accepted.');
                        }
                        return $out;
                    }
                }
                throw new RuntimeException('SMTP response limit exceeded.');
            };
            $write=static function(string $data)use($socket,$timeout):void{
                $n=strlen($data);$at=0;while($at<$n){$timeout();$w=@fwrite($socket,substr($data,$at));if(!$w)throw new RuntimeException('SMTP write not confirmed.');$at+=$w;}
            };
            $cmd=static function(string $line,array $codes)use($write,$read):string{$write($line."\r\n");return $read($codes);};
            $read([220]);$caps=$cmd('EHLO promotetoking.org',[250]);
            if($cfg['security']==='starttls'){
                if(!preg_match('/^STARTTLS\b/im',$caps))throw new RuntimeException('TLS required.');
                $cmd('STARTTLS',[220]);$timeout();if(@stream_socket_enable_crypto($socket,true,STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT|STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)!==true)throw new RuntimeException('TLS negotiation failed.');
                $caps=$cmd('EHLO promotetoking.org',[250]);
            }
            if(preg_match('/^AUTH(?:=|\s).*\bPLAIN\b/im',$caps))$cmd('AUTH PLAIN '.base64_encode("\0".$cfg['username']."\0".$cfg['password']),[235]);
            elseif(preg_match('/^AUTH(?:=|\s).*\bLOGIN\b/im',$caps)){$cmd('AUTH LOGIN',[334]);$cmd(base64_encode($cfg['username']),[334]);$cmd(base64_encode($cfg['password']),[235]);}
            else throw new RuntimeException('Supported SMTP authentication unavailable.');
            if(!$stillCurrent())throw new RuntimeException('Verification request changed.');
            $cmd('MAIL FROM:<'.$cfg['from'].'>',[250]);$cmd('RCPT TO:<'.$to.'>',[250,251]);
            if(!$stillCurrent())throw new RuntimeException('Verification request changed.');
            $cmd('DATA',[354]);if(!$stillCurrent())throw new RuntimeException('Verification request changed.');$write(preg_replace('/^\./m','..',$data).".\r\n");$read([250]);
            // QUIT is not needed to establish acceptance; don't convert accepted mail into a retry.
            @fwrite($socket,"QUIT\r\n");
        }finally{fclose($socket);}
    }
}
