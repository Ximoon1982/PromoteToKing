<?php
declare(strict_types=1);
// An explicit operator invocation only. Never call this file from cron or HTTP.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');
require_once dirname(__DIR__).'/src/Registry.php';
require_once dirname(__DIR__).'/src/Identity.php';
require_once dirname(__DIR__).'/src/VerificationTransport.php';
use P2K\EmailAlerts\{Registry,Identity,VerificationTransport};
use P2K\Green\GreenConfig;
if($argc!==4||!in_array($argv[1],['--status','--send-verification'],true)||!preg_match('/^[1-9][0-9]{0,19}$/D',$argv[3])){fwrite(STDERR,"Usage: php verification.php --status|--send-verification PHYSICAL_WEB_ROOT PLAYER_ID\n");exit(2);}
$claim=null;$store=null;$capacity=null;
try{
    $root=realpath($argv[2]);
    if(!$root||!is_file($root.'/server/team-points/config/config.local.php'))throw new RuntimeException('Physical root unavailable.');
    $physical=require $root.'/server/team-points/config/config.local.php';
    $runtime=rtrim((string)($physical['storage']['runtime_dir']??''),'/');
    if($runtime==='')$runtime=$root.'/data/runtime-v280';
    $control=$runtime.'/release-control';$app=realpath(dirname(__DIR__,3));
    $isPublic=static function()use($control,$app):bool{
        $state=json_decode((string)@file_get_contents($control.'/state.json'),true);$rid=$state['public_release']??'';
        return ($state['mode']??'')==='slots'&&is_string($rid)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/D',$rid)&&$app!==false&&realpath($control.'/runtime-trees/'.$rid.'/app')===$app;
    };
    if(!$isPublic())throw new RuntimeException('Run only from the promoted public runtime tree.');
    unset($physical);
    $key=Registry::playerKey($argv[3]);$store=Registry::open($root);
    if($argv[1]==='--status'){
        echo 'SMTP: '.VerificationTransport::ready($root)."\n";
        $v=$store->verificationStatus($key);echo 'Verification: '.($v['state']??'not_requested')."\nRecruitment delivery: disabled\n";exit;
    }
    $cfg=VerificationTransport::config($root);
    if(!$cfg||!$cfg['verification_enabled'])throw new RuntimeException('Verification transport not enabled.');
    // Use the physical configuration exactly as the production worker does.
    putenv('P2K_TP_CONFIG='.$root.'/server/team-points/config/config.local.php');
    putenv('P2K_PUBLIC_ROOT='.$root);
    require_once dirname(__DIR__,2).'/team-points/src/bootstrap.php';
    require_once dirname(__DIR__,2).'/team-points-green/src/GreenConfig.php';
    $green=GreenConfig::core();
    $identity=Identity::resolve($green,$argv[3],null,time());
    if(!$identity['roster_fresh']||!$identity['current_member'])throw new RuntimeException('Current membership unavailable.');
    $store->bind($identity);$store->membership($key,true);
    $capacity=$store->capacity($root);
    $p=$capacity->profile($cfg,time());
    if(!$capacity->reserve('verification',time(),$p['limit'],false,'verification',$cfg,$p['policy_key']))throw new RuntimeException('SMTP capacity unavailable.');
    $claim=$store->claimVerification($key,time());
    if(!$claim){echo "No current queued verification request. No email sent.\n";exit(3);}
    VerificationTransport::send($cfg,$claim['recipient'],VerificationTransport::message($claim['username'],$claim['token']),static function()use($store,$claim,$green,$identity,$isPublic,$root,$cfg,$capacity,$p):bool{
        $live=VerificationTransport::config($root);
        try{if($live!==$cfg||!$live['verification_enabled']||!$capacity->policyCurrent($live,$p['policy_key'],$p['limit'],false,time()))return false;}
        finally{if(isset($live['password']))sodium_memzero($live['password']);}
        $i=Identity::resolve($green,$identity['player_id'],null,time());
        return $isPublic()&&$i['roster_fresh']&&$i['current_member']&&$store->verificationStillCurrent($claim['record_key'],$claim['revision'],$claim['attempt'],time());
    });
    try{$capacity->outcome(true,time());}catch(Throwable){}
    $store->finishVerification($key,$claim['attempt'],true,time());
    echo "SMTP accepted the requested verification message. Recruitment delivery remains disabled.\n";
}catch(Throwable $e){
    if($e instanceof \P2K\EmailAlerts\SmtpQuotaException&&$capacity)try{$capacity->pause(time());}catch(Throwable){}
    if($claim&&$store)try{$store->finishVerification($claim['record_key'],$claim['attempt'],false,time());}catch(Throwable){}
    fwrite(STDERR,"Verification transport not confirmed. No automatic retry. Check private configuration and request state.\n");exit(1);
}finally{
    if($capacity)$capacity->release();
    if($claim){sodium_memzero($claim['recipient']);sodium_memzero($claim['token']);}
    if(isset($cfg['password']))sodium_memzero($cfg['password']);
}
