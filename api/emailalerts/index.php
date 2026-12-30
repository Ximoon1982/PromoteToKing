<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/server/team-points/src/bootstrap.php';
require_once dirname(__DIR__,2).'/server/emailalerts/src/Registry.php';
require_once dirname(__DIR__,2).'/server/team-points-green/src/GreenConfig.php';
require_once dirname(__DIR__,2).'/server/emailalerts/src/Identity.php';
require_once dirname(__DIR__,2).'/server/emailalerts/src/Simulation.php';
require_once dirname(__DIR__,2).'/server/emailalerts/src/Planner.php';
require_once dirname(__DIR__,2).'/server/emailalerts/src/PlanningAdmin.php';
require_once dirname(__DIR__,2).'/server/emailalerts/src/VerificationTransport.php';
use P2K\EmailAlerts\{Registry,Identity,Simulation,Planner,PlanningAdmin,VerificationTransport,SenderStore};
use P2K\TeamPoints\{ApiException,Auth,OAuthSession,PreviewIsolation};
use P2K\Green\GreenConfig;
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'self'; base-uri 'none'");
ini_set('display_errors','0');
function h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function url(array $q=[]):string{return '/emailalerts/'.($q?'?'.http_build_query($q,'','&',PHP_QUERY_RFC3986):'');}
// Preserve independent pagination, filters and selected detail context.
function adminUrl(array $changes=[],string $anchor=''):string{
    $q=['pra_admin'=>'1'];
    foreach(['q','page','user','history_page','plan_run','runs_page','plans_page','diagnostics_page','events_page','campaign_select','verification_page','delivery_page','sender_page','other_plans_page','digest_schedule_page','all_runs','tab','perf_days'] as $k){
        if(is_string($_GET[$k]??null))$q[$k]=$_GET[$k];
    }
    foreach($changes as $k=>$v){if($v===null)unset($q[$k]);else $q[$k]=$v;}
    return url($q).($anchor!==''?'#'.$anchor:'');
}
function adminPageNumber(string $name):int{
    $v=$_GET[$name]??'1';return is_string($v)&&ctype_digit($v)?max(1,min(100000,(int)$v)):1;
}
function adminPager(array $listing,string $name,string $label,string $anchor,array $context=[]):void{
    $total=(int)$listing['total'];$page=(int)$listing['page'];$size=(int)$listing['size'];$pages=max(1,(int)ceil($total/$size));
    echo '<nav class="pra-pager" aria-label="'.h($label).' pagination"><span class="muted">'.($total?'Showing '.h(($page-1)*$size+1).'–'.h(min($page*$size,$total)).' of '.h($total):'No entries').' · Page '.h($page).' of '.h($pages).'</span>';
    if($page>1)echo '<a href="'.h(adminUrl(array_replace($context,[$name=>$page-1]),$anchor)).'">Previous</a>';
    if($page<$pages)echo '<a href="'.h(adminUrl(array_replace($context,[$name=>$page+1]),$anchor)).'">Next</a>';
    echo '</nav>';
}
function pageStart(string $title,bool $compact=false):void{
    $public=!($GLOBALS['admin']??false);
    $feedbackScript=$public?'<script defer src="/assets/js/pages/emailalerts-feedback.js?v=2.16.12-pra-g3-feedback"></script>':'';
    $trafficScript=$public&&($_SERVER['REQUEST_METHOD']??'GET')==='GET'?'<script defer data-p2k-traffic-analytics="1" src="/assets/js/shared/traffic-analytics.js?v=p2k-2.17.0-g-1"></script>':'';
    echo '<!doctype html><html lang="en"><head><link rel="icon" type="image/x-icon" sizes="16x16 32x32 48x48" href="/favicon.ico?v=p2k-2170-h-1">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/images/p2k-favicon-32.png?v=p2k-2170-h-1">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/images/p2k-apple-touch-icon.png?v=p2k-2170-h-1"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="dark light"><title>'.h($title).' · Promote to King</title><link rel="stylesheet" href="/assets/css/emailalerts.css?v=2.16.12-pra-do"><script defer src="/assets/js/pages/emailalerts-frame.js?v=2.16.11-pra-a2"></script><script defer src="/assets/js/pages/emailalerts-delivery-options.js?v=2.16.12-pra-do"></script>'.$feedbackScript.$trafficScript.'</head><body'.($public?' data-p2k-traffic-page="/emailalerts/"':'').'><main'.($compact?' class="pra-member"':'').($public?' data-pra-public="1"':'').'><header><img src="/assets/images/p2k-logo.jpg" width="56" height="56" alt=""><div><a class="brand" href="/app/">Promote to King</a><p>More than a game, more than a club.</p></div></header><h1>'.h($title).'</h1>';
}
function finish():never{echo '</main></body></html>';exit;}
function notice(string $message,int $status=200):never{http_response_code($status);pageStart('Personal Recruitment Alerts');if(!($GLOBALS['admin']??false)&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&$status>=400)memberFeedbackText(['message'=>$message,'state'=>$status>=500?'warning':'error']);else echo '<p class="notice">'.h($message).'</p>';echo '<p><a href="/app/">Return to dashboard</a></p>';finish();}
/** Public action feedback is emitted from the actual response, never inferred
 * from a click, query string or client-side storage. */
function memberFeedback(string $action,string $message,string $state):void{
    $GLOBALS['praMemberFeedback']=['action'=>$action,'message'=>$message,'state'=>$state];
}
function memberActionLabels(string $action):array{
    return match($action){
        'save'=>['Saving…','Saved'],
        'pause_notifications'=>['Pausing…','Paused'],
        'resume_notifications'=>['Resuming…','Resumed'],
        'register_email'=>['Registering…','Registered'],
        'request_verification'=>['Requesting…','Requested'],
        'confirm_verification'=>['Verifying…','Verified'],
        'unsubscribe','unsubscribe_link'=>['Unsubscribing…','Unsubscribed'],
        default=>['Processing…','Completed']
    };
}
function memberFeedbackTake(string $action):?array{
    $f=$GLOBALS['praMemberFeedback']??null;
    if(!$f||$f['action']!==$action)return null;
    unset($GLOBALS['praMemberFeedback']);return $f;
}
function memberFeedbackText(array $f):void{
    $state=$f['state'];$role=$state==='success'?'status':'alert';
    echo '<p class="pra-action-result pra-result-'.h($state).'" id="pra-action-result" data-pra-result="'.h($state).'" role="'.$role.'" tabindex="-1">'.h($f['message']).'</p>';
}
function memberReceipt(string $action):void{
    $f=memberFeedbackTake($action);if(!$f)return;
    echo '<div class="pra-action-feedback">';
    if($f['state']==='success')echo '<span class="pra-action-completed">✓ '.h(memberActionLabels($action)[1]).'</span>';
    memberFeedbackText($f);echo '</div>';
}
function memberButton(string $action,string $label,string $extra=''):void{
    $f=memberFeedbackTake($action);[$busy,$done]=memberActionLabels($action);$state=$f['state']??'';
    echo '<div class="pra-action-feedback"><button '.$extra.' name="action" value="'.h($action).'" data-pra-action="1" data-pra-label="'.h($label).'" data-pra-busy="'.h($busy).'"'.($f?' data-pra-state="'.h($state).'" aria-describedby="pra-action-result"':'').'>'.h($state==='success'?'✓ '.$done:$label).'</button>';
    if($f)memberFeedbackText($f);echo '</div>';
}
function formToken(string $csrf,string $adminCsrf=''):void{
    echo '<input type="hidden" name="csrf" value="'.h($csrf).'">';
    if($adminCsrf!=='')echo '<input type="hidden" name="admin_csrf" value="'.h($adminCsrf).'">';
}
function praAdminTabs():array{
    return ['overview'=>'Overview','critical'=>'Critical alerts','digests'=>'Digests','simulator'=>'Digest simulator','subscribers'=>'Subscribers','history'=>'Delivery history','capacity'=>'Capacity & Performance','settings'=>'Settings','diagnostics'=>'Technical diagnostics & installation'];
}
function labelStatus(string $s):string{return match($s){'pending_verification'=>'Pending verification','paused'=>'Paused','unsubscribed'=>'Unsubscribed','active'=>'Active','verified_unconfigured'=>'Verified — configure notifications','suspended_membership'=>'Suspended — no longer a member',default=>$s};}
function prefText(array $p):string{
    $options=Registry::digestOptions($p);
    return ($p['frequency']==='custom'?Planner::scheduleLabel($p):ucfirst($p['frequency'])).($p['critical']&&$p['frequency']!=='critical'?' + critical calls':'').' · '.match($p['category']){'league'=>'League only','friendly'=>'Friendly only',default=>'League and friendly'}.' · '.implode(' / ',array_map(static fn($v)=>$v==='chess960'?'Chess960':'Standard',$p['variants'])).' · '.($p['all_times']?'All time controls':implode(', ',$p['time_controls']).' d/m').' · '.($p['timezone']?:'UTC').($p['frequency']==='critical'?'':' · Up to '.$options['digest_max_matches'].' matches / '.$options['digest_window_days'].' days');
}
function deliveryOptions(array $p):void{
    $options=Registry::digestOptions($p);
    echo '<details class="pra-delivery-options" data-pra-delivery-options><summary>Delivery options <span class="muted" data-pra-delivery-summary>Up to '.h($options['digest_max_matches']).' matches · '.h($options['digest_window_days']).' days</span></summary><div class="pra-delivery-gauges">';
    foreach(['digest_max_matches'=>['Maximum matches per digest','matches'],'digest_window_days'=>['Upcoming match window','days']] as $name=>[$label,$unit]){
        $value=$options[$name];
        echo '<div class="pra-delivery-gauge"><label><span>'.h($label).' <output data-pra-delivery-value>'.h($value.' '.$unit).'</output></span><input type="range" name="'.h($name).'" min="5" max="10" step="1" value="'.h($value).'" data-pra-unit="'.h($unit).'" aria-valuetext="'.h($value.' '.$unit).'"></label><div class="pra-delivery-ticks" aria-hidden="true">';
        for($i=5;$i<=10;$i++)echo '<span>'.$i.'</span>';
        echo '</div></div>';
    }
    echo '</div><p class="muted">Applies to digests only. Only qualifying matches are included.</p></details>';
}
function radio(string $name,string $value,string $label,string $current):void{
    echo '<label class="choice"><input type="radio" name="'.h($name).'" value="'.h($value).'"'.($value===$current?' checked':'').'> '.h($label).'</label>';
}
function check(string $name,string $value,string $label,bool $checked):void{
    echo '<label class="choice"><input type="checkbox" name="'.h($name).'" value="'.h($value).'"'.($checked?' checked':'').'> '.h($label).'</label>';
}
$admin=($_GET['pra_admin']??'')==='1'||($_GET['admin']??'')==='1';$post=($_SERVER['REQUEST_METHOD']??'GET')==='POST';$preview=PreviewIsolation::active();
if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','POST'],true))notice('Method not allowed.',405);
try{
    // Unsubscribe links deliberately bypass login and Green; only a same-origin
    // explicit POST carrying the opaque token can change the private registry.
    if(!$admin&&($_GET['unsubscribe']??'')==='1'){
        // The bearer is a fragment, never a request URL or Referer. Keep the
        // same-origin policy so native form POSTs retain their origin evidence.
        if($preview)notice('Candidate preview cannot modify subscriptions.',403);
        if(!$post){
            pageStart('Unsubscribe from Recruitment Alerts');
            echo '<p>Confirm to stop future recruitment emails and remove the saved address. No Chess.com sign-in is required.</p><form method="post" action="/emailalerts/?unsubscribe=1" autocomplete="off"><label>Unsubscribe code<input id="praUnsubscribeCode" type="password" name="unsubscribe_code" pattern="[a-f0-9]{64}" maxlength="64" required autocomplete="off"></label>';memberButton('unsubscribe_link','Confirm unsubscribe');echo '</form><script defer src="/assets/js/pages/emailalerts-unsubscribe.js?v=2.16.11-pra-e2-queue"></script>';
            finish();
        }
        Auth::enforceSameOrigin();
        if(($_POST['action']??'')!=='unsubscribe_link')notice('Unknown unsubscribe action.',400);
        $token=is_string($_POST['unsubscribe_code']??null)?trim($_POST['unsubscribe_code']):'';
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))notice('Invalid unsubscribe code. Reopen the link or use the subscription page.',400);
        $root=(string)(getenv('P2K_PUBLIC_ROOT')?:dirname(__DIR__,2));
        if(getenv('P2K_PUBLIC_ROUTED')==='1'&&!getenv('P2K_PUBLIC_ROOT'))notice('Physical public root unavailable.',503);
        $withdrawn=Registry::open($root)->unsubscribeWithToken($token);
        pageStart('Unsubscribe from Recruitment Alerts');
        memberFeedback('unsubscribe_link',$withdrawn?'You have unsubscribed. Your stored email address has been removed.':'This link is no longer current, or has already been used. You may manage your subscription on the member page.',$withdrawn?'success':'warning');
        memberReceipt('unsubscribe_link');
        echo '<p><a href="/emailalerts/">Return to subscription configuration</a></p>';finish();
    }
    $identity=null;$playerId=null;$green=null;
    if($preview){
        if($post)notice('Candidate preview is read-only. No subscription changes or storage initialization are allowed.',403);
        $user=Registry::username(PreviewIsolation::username());
        if($admin&&!PreviewIsolation::adminReadAuthorized())notice('Administrator authorization required.',403);
        $csrf='';$adminCsrf='';
    }else{
        // Real server-side OAuth only; never trust display-name or simulated OAuth.
        $user=OAuthSession::authenticatedUsername(false);
        if($user===''){
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            http_response_code(401);pageStart('Personal Recruitment Alerts');
            $verifyLanding=!$admin&&($_GET['verify']??'')==='1';
            $return=$admin?['pra_admin'=>'1']:($verifyLanding?['verify'=>'1']:[]);
            echo '<p>Sign in with Chess.com to access your subscription.</p><a class="button"'.($verifyLanding?' id="praVerificationLogin"':'').' href="/server/team-points/public/oauth.php?action=login&amp;return='.h(rawurlencode(url($return))).'">Sign in with Chess.com</a>';
            if($verifyLanding)echo '<p id="praVerificationNotice" role="status">Sign in using the Chess.com account that requested verification. If verification does not resume, reopen the email link after signing in.</p><script defer src="/assets/js/pages/emailalerts-verification.js?v=2.16.11-pra-e2-ui"></script>';
            finish();
        }
        $user=Registry::username($user);
        $csrf=(string)($_SESSION['oauth_csrf']??'');
        if(!$admin)$playerId=Identity::sessionId($_SESSION);
        if($post){
            Auth::enforceSameOrigin();
            OAuthSession::assertCsrf(is_string($_POST['csrf']??null)?$_POST['csrf']:'');
        }
        if(!hash_equals($user,OAuthSession::authenticatedUsername(true)))notice('Your Chess.com session expired. Please sign in again.',401); // release OAuth lock and restore session runtime
        $adminCsrf='';
        if($admin){
            // Require existing secured P2K admin session AND the same real OAuth identity.
            // Legacy machine tokens must not grant access to this registry.
            if($post)$_SERVER['HTTP_X_P2K_CSRF']=is_string($_POST['admin_csrf']??null)?$_POST['admin_csrf']:'';
            // The previous OAuth session ID must not be reused to open P2KTPSESSID.
            // A direct link can lack Origin/Referer; only a read is allowed in that case.
            session_id('');
            try{$adminCsrf=Auth::requireBrowserAdminForUser($user);}
            catch(ApiException $e){
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                if($post||!in_array($e->errorCode,['ADMIN_SESSION_REQUIRED','ORIGIN_NOT_ALLOWED'],true))throw $e;
                http_response_code($e->httpStatus);
                pageStart('Recruitment Alerts — Administration');
                echo '<p class="notice">A separate secured administrator session is required. Reconnect using your current Chess.com login.</p>';
                echo '<p><button id="praReconnect" type="button">Reconnect administrator session</button></p><p id="praReconnectStatus" role="status"></p><script defer src="/assets/js/pages/emailalerts-reconnect.js?v=2.16.12-pra-g2"></script>';
                echo '<p><a target="_top" href="/app/?view=admin&amp;adminCategory=members&amp;adminDetail=email-alerts">Return to Administration</a></p>';
                finish();
            }
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        }
    }
    $withdrawal=$post&&($_POST['action']??'')==='unsubscribe'&&!$admin;
    $pauseRequest=$post&&($_POST['action']??'')==='pause_notifications'&&!$admin;$pauseFallback=false;
    if(!$admin&&!$preview){
        if($playerId===null)notice('Your secured Chess.com session has no confirmed player ID. Sign in again before configuring alerts.',503);
        if(!$withdrawal){
            try{$green=GreenConfig::core();$identity=Identity::resolve($green,$playerId,$user);}
            catch(\Throwable){$identity=null;}
            if($pauseRequest&&(!$identity||!$identity['roster_fresh']||!$identity['current_member'])){$pauseFallback=true;$identity=null;}
            elseif(!$identity||!$identity['roster_fresh']){
                http_response_code(503);pageStart('Personal Recruitment Alerts');
                echo '<p class="notice">Membership or identity verification is unavailable or stale. Please retry after synchronization.</p>';
                echo '<form method="post" action="/emailalerts/">';formToken($csrf);
                memberButton('unsubscribe','Unsubscribe and remove email','class="secondary"');echo '</form>';finish();
            }
        }
    }
    $webRoot=(string)(getenv('P2K_PUBLIC_ROOT')?:dirname(__DIR__,2));
    if(!$preview&&getenv('P2K_PUBLIC_ROUTED')==='1'&&!getenv('P2K_PUBLIC_ROOT'))notice('Physical public root unavailable.',503);
    // Dedicated admin-only, CSRF-checked dry run before touching private
    // registry, scheduler, delivery controls or transport configuration.
    if($admin&&($_GET['tab']??'')==='simulator'){
        require_once dirname(__DIR__,2).'/server/emailalerts/src/DigestSimulator.php';
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://images.chess.com https://images.chesscomfiles.com; form-action 'self'; frame-ancestors 'self'; base-uri 'none'");
        $prepared=\P2K\EmailAlerts\DigestSimulator::prepareRequest($webRoot,$preview,$post);
        pageStart('Recruitment Alerts — Administration');
        echo '<p><a href="'.h(url()).'">Member subscription page</a> · <a href="/app/?page=administration">Return to Administration</a></p><nav class="pra-tabs" aria-label="Recruitment administration">';
        foreach(praAdminTabs() as $key=>$label)if($key!=='diagnostics')echo '<a'.($key==='simulator'?' aria-current="page"':'').' href="'.h(adminUrl(['tab'=>$key,'plan_run'=>null,'campaign_select'=>null])).'">'.h($label).'</a>';
        echo '</nav><p class="pra-technical-link"><a href="'.h(adminUrl(['tab'=>'diagnostics','plan_run'=>null,'campaign_select'=>null])).'">Technical diagnostics &amp; installation</a></p>';
        \P2K\EmailAlerts\DigestSimulator::render($csrf,$adminCsrf,$preview,$prepared);
        finish();
    }
    $diag=$preview?['sqlite'=>extension_loaded('pdo_sqlite'),'sodium'=>extension_loaded('sodium'),'storage_ready'=>false,'enrollment_enabled'=>false,'delivery_enabled'=>false]:Registry::diagnostics($webRoot);
    $store=$diag['storage_ready']?Registry::open($webRoot):null;
    $message='';$recordKey=$user;
    $transportStatus=(!$preview&&$store)?VerificationTransport::ready($webRoot):'Not configured';
    $verificationWorker=(!$preview&&$store)?$store->verificationWorkerState():['enabled'=>false,'last_attempt'=>0,'last_finished'=>0,'last_status'=>'never'];
    if(!$admin&&!$preview){
        $recordKey=Registry::playerKey($playerId);
        if($withdrawal&&$store&&!$store->own($recordKey)){
            // An unbound legacy record cannot be withdrawn solely by username.
            try{$identity=Identity::resolve(GreenConfig::core(),$playerId,$user);}
            catch(\Throwable){notice('Identity verification is needed to withdraw a legacy subscription. Retry when Green is available.',503);}
        }
        if($store&&$identity!==null){
            try{$recordKey=$store->bind($identity);if($identity['roster_fresh'])$store->membership($recordKey,$identity['current_member']);}
            catch(InvalidArgumentException $e){notice($e->getMessage(),409);}
        }
        if(!$withdrawal&&!$pauseFallback&&!$identity['current_member']){
            http_response_code(403);pageStart('Personal Recruitment Alerts');
            echo '<p class="notice">Subscription configuration is available only to current Promote to King members.</p>';
            echo '<form method="post" action="/emailalerts/">';formToken($csrf);
            memberButton('unsubscribe','Unsubscribe and remove email','class="secondary"');echo '</form>';finish();
        }
    }
    $simulation=null;$reconcileResult=null;$planRunId=max(0,(int)($_GET['plan_run']??0));
    if($post){
        try{
            $action=$_POST['action']??'';
            if($admin){
                if($action==='initialize'){$store=Registry::initialize($webRoot);$message='Private storage initialized. Enrollment remains paused.';}
                elseif($action==='enrollment'&&$store){$store->setEnrollment(($_POST['enabled']??'')==='1',$user);$message='Enrollment settings saved.';}
                elseif($action==='verification_automatic'&&$store){
                    $enable=($_POST['enabled']??'')==='1';
                    if($enable&&$transportStatus!=='Ready — manual pilot only')throw new InvalidArgumentException('Configure and enable the protected SMTP transport first.');
                    $store->setVerificationWorker($enable,$user);$verificationWorker=$store->verificationWorkerState();
                    $message='Automatic verification settings saved. Recruitment delivery controls are unchanged.';
                }
                elseif($store&&in_array($action,['capacity_configure','capacity_disable'],true)){
                    if(($_POST['confirm_policy']??'')!=='1')throw new InvalidArgumentException('Explicit capacity policy acknowledgement is required.');
                    $capacity=$store->capacity($webRoot);
                    if($action==='capacity_disable'){$capacity->disable(time(),$user);$message='Automatic capacity progression disabled. Conservative G2 cadence restored; quotas and delivery permissions remain protected.';}
                    else{
                        $day=is_string($_POST['mailbox_created']??null)?$_POST['mailbox_created']:'';
                        $ceiling=is_string($_POST['admin_ceiling']??null)&&ctype_digit($_POST['admin_ceiling'])?(int)$_POST['admin_ceiling']:0;
                        if(($_POST['confirm_ionos']??'')!=='1')throw new InvalidArgumentException('Confirm the IONOS Email Basic/Pro product and dedicated mailbox before enabling automatic capacity progression.');
                        $cfg=VerificationTransport::config($webRoot);
                        if(!$cfg)throw new InvalidArgumentException('Configure the protected SMTP transport first.');
                        try{$capacity->configure($cfg,$day,$ceiling,time(),$user);}
                        finally{sodium_memzero($cfg['password']);}
                        $message='IONOS capacity policy saved. Existing scope and queued permissions are unchanged.';
                    }
                }
                elseif($store&&$action==='sender_control'){
                    $kind=is_string($_POST['channel']??null)?$_POST['channel']:'';
                    $mode=is_string($_POST['mode']??null)?$_POST['mode']:(($_POST['enabled']??'')==='1'?'pilot':'paused');
                    if(!in_array($mode,['paused','pilot','production'],true))throw new InvalidArgumentException('Invalid delivery mode.');
                    if($mode==='pilot'&&($_POST['confirm_pilot']??'')!=='1')throw new InvalidArgumentException('Explicit pilot authorization is required.');
                    if($mode==='production'&&(($_POST['confirm_production']??'')!=='1'||($_POST['confirm_capacity']??'')!=='1'))throw new InvalidArgumentException('Explicit production authorization and delivery capacity acknowledgement are required.');
                    if($mode!=='paused'&&!in_array($transportStatus,['Ready — manual pilot only','Configured — verification paused'],true))throw new InvalidArgumentException('Configure the protected SMTP transport first.');
                    $sender=$store->sender();
                    $pilots=$mode==='pilot'?$sender->resolvePilots(is_string($_POST['pilot_users']??null)?$_POST['pilot_users']:'ximoon'):[];
                    $sender->setMode($kind,$mode,$pilots,$user,time());
                    $message=$mode==='paused'?'Recruitment delivery paused. Queued deliveries for the paused channel cannot resume automatically.':($mode==='pilot'&&$pilots===[SenderStore::PILOT]?'Live pilot delivery enabled for ximoon only.':('Delivery scope updated: '.SenderStore::modeLabel($sender->controls()[$kind]).'.')).' Create a fresh campaign or wait for a new due digest.';

                }
                elseif($store&&in_array($action,['delivery_stage','delivery_cancel'],true)){
                    if(($_POST['confirm_delivery']??'')!=='1')throw new InvalidArgumentException('Explicit confirmation is required.');
                    $runId=max(0,(int)($_POST['run_id']??0));$planRunId=$runId;$delivery=$store->delivery();
                    if($action==='delivery_stage')$message=$delivery->stageRun($runId,$user,time()).' delivery entries staged and held. No emails generated or sent.';
                    else $message=$delivery->cancelRun($runId,$user,time()).' held entries cancelled. No emails sent.';
                }
                elseif($action==='reconcile'&&$store){
                    $reconcileResult=Simulation::reconcile($store,GreenConfig::core(),max(1,(int)($_POST['page']??1)));
                    $message='Membership reconciliation: '.json_encode($reconcileResult,JSON_THROW_ON_ERROR);
                }elseif($action==='simulate'&&$store){
                    $key=is_string($_POST['record_key']??null)?$_POST['record_key']:'';
                    $row=$store->own($key);
                    if(!$row)throw new InvalidArgumentException('Subscriber not found.');
                    $memo=null;$simulation=Simulation::run($row,GreenConfig::core(),null,null,false,null,$memo,\P2K\EmailAlerts\MembershipPreparation::browser());
                    $message='Simulation complete. No emails generated or sent.';
                }elseif($store&&is_string($action)&&in_array($action,['plan_automatic','plan_start','plan_step','plan_approve','plan_send','plan_review','plan_cancel'],true)){
                    $ledger=$store->planning();$now=time();
                    if($action==='plan_automatic'){$ledger->setAutomatic(($_POST['enabled']??'')==='1',$user,$now);$message='Automatic planning settings saved. Live digest permission is controlled separately.';}
                    else{
                        $planRunId=max(0,(int)($_POST['run_id']??0));
                        if($action==='plan_cancel'){$ledger->cancel($planRunId,$user,$now);$message='Planning run cancelled. Remaining queued deliveries are invalidated; accepted emails cannot be recalled.';}
                        else{
                            $planner=new Planner($store,GreenConfig::core(),\P2K\EmailAlerts\MembershipPreparation::boundedGateway());
                            if($action==='plan_start'){
                                $kind=is_string($_POST['kind']??null)?$_POST['kind']:'';
                                $ids=is_array($_POST['matches']??null)?$_POST['matches']:[];
                                $note=is_string($_POST['campaign_message']??null)?$_POST['campaign_message']:'';
                                $replaceId=max(0,(int)($_POST['replace_preview']??0));
                                if($replaceId){
                                    $previous=$ledger->run($replaceId);
                                    if($kind!=='critical'||$previous['kind']!=='critical'||!in_array($previous['status'],['building','previewed'],true))throw new InvalidArgumentException('This campaign is no longer an editable preview. Cancel the previous run explicitly or start a new campaign.');
                                }
                                $planRunId=$planner->start($kind,$ids,$note,$user,$now);
                                if($replaceId)try{$ledger->cancel($replaceId,$user,$now,true);}catch(InvalidArgumentException $e){$ledger->cancel($planRunId,$user,$now);throw $e;}
                            }elseif(in_array($action,['plan_approve','plan_send'],true)){
                                if(($_POST['confirm_plan']??'')!=='1')throw new InvalidArgumentException('Explicit approval is required.');
                                if($action==='plan_send'){
                                    $sender=$store->sender();$epoch=(int)($_POST['sender_epoch']??-1);
                                    if(!in_array($transportStatus,['Ready — manual pilot only','Configured — verification paused'],true)||!$sender->canAuthorize($ledger->run($planRunId),$now)||(int)$sender->controls()['critical']['epoch']!==$epoch)throw new InvalidArgumentException('Live authorization is unavailable or changed. Create a fresh eligible preview.');
                                    $ledger->approve($planRunId,$user,$now);
                                    $sender->authorize($planRunId,$epoch,$user,$now);
                                }else $ledger->approve($planRunId,$user,$now);
                            }elseif($action==='plan_review'){
                                if($store->sender()->hasIntent($planRunId))throw new InvalidArgumentException('A live-authorized campaign is revalidated by the sender. Cancel and create a fresh preview to change it.');
                                $ledger->startReview($planRunId,$user,$now);
                            }
                            $run=$planner->step($planRunId,$now,microtime(true)+5.0);
                            $message='Planning run #'.$planRunId.' · '.str_replace('_',' ',$run['status']).'. No emails generated or sent.';
                            if($run['kind']==='critical'&&$store->sender()->hasIntent($planRunId)){
                                $sender=$store->sender();$channel=$sender->controls()['critical'];
                                $scope=$channel['mode']==='pilot'&&array_column($channel['pilots'],'record_key')===[SenderStore::PILOT]?'live pilot delivery to ximoon only':'live delivery to '.$sender->audienceCount($planRunId).' reviewed recipient(s)';
                                $message=$run['status']==='authorized'?'Campaign #'.$planRunId.' authorized for '.$scope.'. The maintenance worker will revalidate and process the eligible plans. No email has been sent by this request.':'Campaign #'.$planRunId.' live authorization recorded. The maintenance worker will continue bounded audience revalidation.';
                            }elseif($run['kind']==='critical'&&$run['status']==='authorized'&&in_array($action,['plan_approve','plan_step'],true)&&($_POST['stage_after_approval']??'')==='1'){
                                $staged=$store->delivery()->stageRun($planRunId,$user,time());
                                $message.=' '.$staged.' delivery entries staged and held.';
                            }
                        }
                    }
                }else throw new InvalidArgumentException('Unknown administrative action or storage unavailable.');
                $diag=Registry::diagnostics($webRoot);
            }else{
                if(!$store)throw new InvalidArgumentException('Subscriptions are not open yet.');
                if($action==='unsubscribe'){$store->unsubscribe($recordKey);$message='You have unsubscribed. Your stored email address has been removed.';}
                elseif($action==='register_email'){
                    if($transportStatus!=='Ready — manual pilot only')throw new InvalidArgumentException('Email registration is temporarily unavailable.');
                    $store->save($recordKey,$_POST,$identity['username'],'register');
                    $message='Email registered. Verification requested automatically. Open the link in your email when it arrives.';
                }elseif(in_array($action,['pause_notifications','resume_notifications'],true)){
                    $revision=$_POST['revision']??null;if(!is_string($revision)||!ctype_digit($revision))throw new InvalidArgumentException('Reload before changing notification status.');
                    $paused=$action==='pause_notifications';
                    $store->setNotificationsPaused($recordKey,$paused,(int)$revision,time());
                    $message=$paused?'Notifications paused. Your verified address and preferences are preserved.':'Notifications resumed. Only future scheduled periods are eligible.';
                }elseif($action==='save'){
                    $store->save($recordKey,$_POST,$identity['username'],'configure');
                    $message='Preferences saved. Your address remains verified.';
                }elseif($action==='request_verification'){
                    if($transportStatus!=='Ready — manual pilot only')throw new InvalidArgumentException('Verification transport is not available yet.');
                    $store->requestVerification($recordKey,time());$message=$verificationWorker['enabled']?'Verification requested. The maintenance worker will process your queued request. Recruitment delivery requires verified, configured consent and an enabled delivery scope.':'Verification requested. A server operator must release the verification message. Recruitment delivery requires verified, configured consent and an enabled delivery scope.';
                }elseif($action==='confirm_verification'){
                    $store->confirmVerification($recordKey,is_string($_POST['verification_code']??null)?trim($_POST['verification_code']):'',time());$message='Email address verified. Configure your notification preferences to qualify for recruitment delivery.';
                }else throw new InvalidArgumentException('Unknown subscription action.');
            }
        }catch(InvalidArgumentException $e){http_response_code(400);$message=$e->getMessage();}
        catch(\Throwable){http_response_code(503);$message='Unable to complete this operation. Check the private storage and Green database diagnostics; no email was sent.';}
    }
    if($admin){
        if(!$post&&isset($_GET['plan_preview'])){
            if($preview||!$store)notice('Message preview unavailable in candidate preview or without private storage.',403);
            PlanningAdmin::preview($store,$planRunId,max(0,(int)$_GET['plan_preview']),is_string($_GET['format']??null)?$_GET['format']:'html',$webRoot);
        }
        $tabs=praAdminTabs();
        $tab=is_string($_GET['tab']??null)&&isset($tabs[$_GET['tab']])?$_GET['tab']:'';
        $selectedRun=null;
        if($store&&$planRunId)try{$selectedRun=$store->planning()->run($planRunId);}catch(\InvalidArgumentException){}
        // Old bookmarks and POST forms keep working; actions always return to their workspace.
        if($post){
            $tab=match($_POST['action']??''){
                'initialize','reconcile'=>'diagnostics',
                'enrollment','verification_automatic','sender_control'=>'settings',
                'capacity_configure','capacity_disable'=>'capacity',
                'simulate'=>'subscribers',
                'delivery_stage','delivery_cancel'=>in_array($tab,['critical','digests','diagnostics'],true)?$tab:'history',
                'plan_automatic'=>'digests',
                'plan_start','plan_step','plan_approve','plan_send','plan_review','plan_cancel'=>($selectedRun['kind']??($_POST['kind']??''))==='critical'?'critical':'digests',
                default=>$tab
            };
        }
        if($tab==='')$tab=($selectedRun!==null)?($selectedRun['kind']==='critical'?'critical':'digests'):((($_GET['campaign_select']??'')==='1')?'critical':(isset($_GET['user'])||isset($_GET['q'])||isset($_GET['history_page'])||isset($_GET['page'])?'subscribers':(isset($_GET['verification_page'])||isset($_GET['delivery_page'])||isset($_GET['sender_page'])?'history':'overview')));
        if(!$store&&!$preview&&$tab!=='diagnostics')$tab='diagnostics';
        $_GET['tab']=$tab;
        if($selectedRun!==null&&in_array($tab,['critical','digests'],true)&&(($selectedRun['kind']==='critical')!==($tab==='critical'))){$planRunId=0;$selectedRun=null;unset($_GET['plan_run']);}
        if($planRunId)$_GET['plan_run']=(string)$planRunId;
        if($post&&($_POST['action']??'')==='plan_start'&&$selectedRun!==null)unset($_GET['campaign_select']);
        $sender=$store&&!$preview?$store->sender():null;$channels=$sender?$sender->controls():[];
        $liveEnabled=$sender&&($channels['critical']['enabled']||$channels['digest']['enabled']);
        $liveLabel=$liveEnabled?'Critical: '.SenderStore::modeLabel($channels['critical']).' · Digests: '.SenderStore::modeLabel($channels['digest']):'Disabled — verification transport only';
        pageStart('Recruitment Alerts — Administration');
        if($tab==='critical')echo '<script defer src="/assets/js/shared/match-lineup-model.js?v=p2k-2.17.0-h1-lineup-1"></script>';
        echo '<script defer src="/assets/js/pages/emailalerts-pagination.js?v=2.16.12-pra-g32"></script>';
        echo '<p><a href="'.h(url()).'">Member subscription page</a> · <a href="/app/?page=administration">Return to Administration</a></p>';
        if($preview)echo '<p class="notice">Candidate preview: isolated read-only display. Production registry and key are not accessed.</p>';
        echo '<nav id="pra-tabs" class="pra-tabs" aria-label="Recruitment administration"'.($post&&$tab==='critical'?' data-pra-review="1"':'').'>';
        foreach($tabs as $key=>$label)if($key!=='diagnostics')echo '<a'.($tab===$key?' aria-current="page"':'').' href="'.h(adminUrl(['tab'=>$key,'plan_run'=>null,'campaign_select'=>null])).'">'.h($label).'</a>';
        echo '</nav><p class="pra-technical-link"><a href="'.h(adminUrl(['tab'=>'diagnostics','plan_run'=>null,'campaign_select'=>null])).'">Technical diagnostics &amp; installation</a></p><div id="pra-workspace"></div>';
        if($message!=='')echo '<p class="notice" role="status">'.h($message).'</p>';
        if($tab==='capacity'){
            if($store&&!$preview)PlanningAdmin::renderCapacity($store,$webRoot,$csrf,$adminCsrf);
            else echo '<section><h2>Capacity &amp; Performance</h2><p>Candidate preview: no access to the live SMTP ledger or mailbox configuration. Production policy will not change on installation.</p></section>';
            finish();
        }
        if($tab==='overview'){
            echo '<section><h2>Overview</h2><p class="notice">'.($liveEnabled?h($liveLabel):'Recruitment email delivery is disabled.').' Verification may operate independently.</p>';
            if($store){
                $c=$store->counts();$v=$store->verificationCounts();$d=$store->delivery()->counts(time());
                echo '<div class="stats"><div><strong>'.h($c['active']).'</strong>Active subscribers</div><div><strong>'.h($c['pending_verification']).'</strong>Pending verification</div><div><strong>'.h($v['verified']??0).'</strong>Confirmed addresses</div><div><strong>'.h($c['verified_unconfigured']).'</strong>Awaiting configuration</div><div><strong>'.h($d['held']).'</strong>Held delivery entries</div><div><strong>'.h($store->planning()->automatic()?'Enabled':'Paused').'</strong>Automatic digest planning</div></div>';
                try{
                    $summary=PlanningAdmin::capacitySnapshot($store,$webRoot,time());
                    if($summary){$s=$summary['stats'];echo '<p>SMTP reservations, rolling hour: <strong>'.h($s['total']).' / '.h($s['limit']).'</strong> · '.h($s['accepted_total']).' accepted · <a href="'.h(adminUrl(['tab'=>'capacity','plan_run'=>null])).'">Capacity &amp; Performance</a></p>';}
                }catch(\Throwable){}
                echo '<p>Enrollment: '.h($diag['enrollment_enabled']?'Open':'Paused').' · Automatic verification: '.h($verificationWorker['enabled']?'Enabled':'Paused').'</p><div class="pra-plan-actions"><a class="button" href="'.h(adminUrl(['tab'=>'critical','plan_run'=>null,'campaign_select'=>null])).'">Create critical alert</a><a class="button secondary" href="'.h(adminUrl(['tab'=>'digests','plan_run'=>null])).'">Preview digests</a><a class="button secondary" href="'.h(adminUrl(['tab'=>'subscribers'])).'">Manage subscribers</a></div>';
            }else echo '<p>Private registry not available in this view.</p>';
            echo '</section>';finish();
        }
        if(in_array($tab,['diagnostics','settings'],true)){
        echo '<section><h2>Service status</h2><dl><dt>Private storage</dt><dd>'.($diag['storage_ready']?'Ready':'Not initialized').'</dd><dt>PDO SQLite</dt><dd>'.($diag['sqlite']?'Available':'Unavailable').'</dd><dt>Sodium encryption</dt><dd>'.($diag['sodium']?'Available':'Unavailable').'</dd><dt>Enrollment</dt><dd>'.($diag['enrollment_enabled']?'Open':'Paused').'</dd><dt>Email delivery</dt><dd>'.h($liveLabel).'</dd></dl>';
        if(!$preview){
            if(!$store){
                echo '<p>Initialize private storage outside the public web root. The encryption key is generated on the host and never shown.</p>';
                if(isset($diag['storage_error']))echo '<p class="notice">Storage or key unavailable. Do not delete or regenerate existing keys; check permissions and PHP extensions.</p>';
                echo '<form method="post" action="'.h(adminUrl(['tab'=>'diagnostics'],'pra-workspace')).'">';formToken($csrf,$adminCsrf);
                echo '<button name="action" value="initialize">Initialize private storage</button></form>';
            }elseif($tab==='settings'){
                echo '<form method="post" action="'.h(adminUrl(['tab'=>'settings'],'pra-workspace')).'">';formToken($csrf,$adminCsrf);
                echo '<input type="hidden" name="enabled" value="'.($diag['enrollment_enabled']?'0':'1').'"><button name="action" value="enrollment">'.($diag['enrollment_enabled']?'Pause enrollment':'Open pilot enrollment').'</button></form><p>Enrollment begins with email registration and verification. Notification preferences are configured after verification. Recruitment sending has independent delivery controls.</p>';
            }
        }
        echo '</section>';
        }
        if($tab==='diagnostics'){
            if(!$preview){
                echo '<section><h2>Green club-membership cache</h2><p class="muted">72-hour refresh target. Existing Green player worker; missing or stale membership evidence is not treated as eligibility.</p>';
                try{
                    $coverage=\P2K\Green\PlayerClubMemberships::coverage(GreenConfig::core(),time());
                    $members=(int)$coverage['members'];$fresh=(int)$coverage['fresh'];
                    echo '<dl><dt>Current members</dt><dd>'.h($members).'</dd><dt>Fresh complete club lists</dt><dd>'.h($fresh).' / '.h($members).' ('.h($members?($fresh===$members?'100.0':number_format(min(99.9,100*$fresh/$members),1)):'0.0').'%)</dd><dt>Not yet acquired</dt><dd>'.h($coverage['missing']).'</dd><dt>Stale</dt><dd>'.h($coverage['stale']).'</dd><dt>Stable player identity pending</dt><dd>'.h($coverage['identity_pending']).'</dd><dt>Retry cooldown</dt><dd>'.h($coverage['retry_wait']).'</dd><dt>Oldest successful snapshot (UTC)</dt><dd>'.h($coverage['oldest_checked_at']?gmdate('Y-m-d H:i',(int)$coverage['oldest_checked_at']):'—').'</dd></dl>';
                }catch(Throwable){echo '<p>Cache not available yet — waiting for Green schema convergence or acquisition.</p>';}
                echo '</section>';
            }
            echo '<section><h2>Technical diagnostics &amp; installation</h2><dl><dt>SMTP configuration</dt><dd>'.h($transportStatus==='Ready — manual pilot only'&&$verificationWorker['enabled']?'Ready — automatic verification enabled':$transportStatus).'</dd><dt>Automatic verification worker</dt><dd>'.($verificationWorker['enabled']?'Enabled':'Paused').'</dd><dt>Last automatic attempt (UTC)</dt><dd>'.h($verificationWorker['last_attempt']?gmdate('Y-m-d H:i:s',$verificationWorker['last_attempt']):'Never').'</dd><dt>Last attempt result</dt><dd>'.h(str_replace('_',' ',$verificationWorker['last_status'])).'</dd></dl><p>Private SMTP configuration is operator-provisioned outside the public web root. Never display credentials or regenerate an existing encryption key. Install cumulative candidates through Release Control: preview, then promote. The dedicated worker processes verification and recruitment when healthy; maintenance provides the conservative fallback.</p>';
            if($store&&!$preview){
                PlanningAdmin::deliverySummary($sender,time());
                echo '<h3>Membership reconciliation</h3><form method="post" action="'.h(adminUrl(['tab'=>'diagnostics'],'pra-workspace')).'">';formToken($csrf,$adminCsrf);echo '<label>Registry page to reconcile <input name="page" type="number" min="1" value="1"></label><button name="action" value="reconcile">Reconcile membership and aliases (50 records)</button></form><p class="muted">Uses synchronized Green data only. No emails are sent.</p>';
                echo '<details><summary>Read-only host verification diagnostic</summary><p>Run from the physical P2K checkout. Use the promoted runtime script and the PHP 8.5 CLI. Substitute the player ID if checking another subscriber.</p><pre class="pra-command">'.h(<<<'SHELL'
ROOT="$(cd ~/PromoteToKing && pwd -P)"
VERIFY=$(/usr/bin/php8.5-cli -d display_errors=stderr -d error_reporting=-1 -d zend.exception_ignore_args=1 -r '
$r=realpath($argv[1]);
$c=require $r."/server/team-points/config/config.local.php";
$d=rtrim($c["storage"]["runtime_dir"]??"","/");
if($d==="")$d=$r."/data/runtime-v280";
$s=json_decode(file_get_contents($d."/release-control/state.json"),true);
echo $d."/release-control/runtime-trees/".$s["public_release"]."/app/server/emailalerts/bin/verification.php";
' "$ROOT")
/usr/bin/php8.5-cli -d display_errors=stderr -d error_reporting=-1 -d zend.exception_ignore_args=1 "$VERIFY" --status "$ROOT" 97178750
echo "Exit status: $?"
SHELL
                ).'</pre></details>';
            }
            echo '</section>';finish();
        }
        if($store&&!$preview&&in_array($tab,['settings','history'],true)){
            $verificationWorker=$store->verificationWorkerState();$vc=$store->verificationCounts();
            echo '<section id="pra-verification-transport"><h2>Verification transport</h2><dl><dt>SMTP configuration</dt><dd>'.h($transportStatus==='Ready — manual pilot only'&&$verificationWorker['enabled']?'Ready — automatic verification enabled':$transportStatus).'</dd><dt>Automatic verification worker</dt><dd>'.($verificationWorker['enabled']?'Enabled':'Paused').'</dd><dt>Last automatic attempt (UTC)</dt><dd>'.h($verificationWorker['last_attempt']?gmdate('Y-m-d H:i:s',$verificationWorker['last_attempt']):'Never').'</dd><dt>Last attempt result</dt><dd>'.h(str_replace('_',' ',$verificationWorker['last_status'])).'</dd><dt>Queued requests</dt><dd>'.h($vc['queued']??0).'</dd><dt>SMTP accepted</dt><dd>'.h($vc['sent']??0).'</dd><dt>Confirmed</dt><dd>'.h($vc['verified']??0).'</dd><dt>Not confirmed / in progress</dt><dd>'.h(($vc['failed']??0)+($vc['sending']??0)).'</dd></dl><p>Automatic processing is opt-in. The automatic worker prioritizes verification within the shared SMTP capacity, subject to available runtime budget and fresh membership. Failed or ambiguous transmissions are never automatically retried. Credentials, addresses and codes are not displayed. Recruitment delivery has independent controls.</p>';
            if($tab==='settings'&&($verificationWorker['enabled']||$transportStatus==='Ready — manual pilot only')){
                echo '<form method="post" action="'.h(adminUrl([],'pra-verification-transport')).'">';formToken($csrf,$adminCsrf);
                echo '<input type="hidden" name="enabled" value="'.($verificationWorker['enabled']?'0':'1').'"><button name="action" value="verification_automatic">'.($verificationWorker['enabled']?'Pause automatic verification':'Enable automatic verification').'</button></form>';
            }
            if($tab==='history'){
            $vp=$store->verificationPage(adminPageNumber('verification_page'));
            echo '<h3>Verification requests</h3><div class="scroll"><table><thead><tr><th>Username</th><th>State</th><th>Requested (UTC)</th><th>Updated (UTC)</th><th>Result</th></tr></thead><tbody>';
            foreach($vp['rows'] as $v)echo '<tr><td>'.h($v['username']).'</td><td>'.h(str_replace('_',' ',$v['state'])).'</td><td>'.h(gmdate('Y-m-d H:i:s',(int)$v['requested'])).'</td><td>'.h(gmdate('Y-m-d H:i:s',(int)$v['updated'])).'</td><td>'.h(str_replace('_',' ',$v['reason'])).'</td></tr>';
            echo '</tbody></table></div>';adminPager($vp,'verification_page','Verification requests','pra-verification-transport');}echo '</section>';
        }
        if($tab==='settings'){
            echo '<section id="pra-sender-controls"><h2>Recruitment transmission</h2><p>Critical alerts and automatic digests have independent delivery scopes. An existing pilot stays a pilot on installation. Production delivery is never enabled by an upgrade. Held entries cannot be released for transmission.</p>';
            if($sender){
                echo '<p>Pilot subscription: '.($sender->pilotReady()?'Verified and configured':'Not available').'</p>';
                echo '<p><a href="'.h(adminUrl(['tab'=>'capacity','plan_run'=>null])).'">Capacity &amp; Performance</a> — worker health, current hourly usage and automatic quota progression.</p>';
                $smtpReady=in_array($transportStatus,['Ready — manual pilot only','Configured — verification paused'],true);
                foreach(['critical'=>'Critical alerts','digest'=>'Automatic digests'] as $k=>$label){
                    $c=$channels[$k];$on=$c['enabled'];
                    echo '<h3>'.h($label).' — '.h(SenderStore::modeLabel($c)).'</h3>';
                    if($on){
                        echo '<form method="post" action="'.h(adminUrl(['tab'=>'settings'])).'">';formToken($csrf,$adminCsrf);
                        echo '<input type="hidden" name="channel" value="'.h($k).'"><input type="hidden" name="mode" value="paused"><button class="secondary" name="action" value="sender_control">Pause '.h(strtolower($label)).'</button></form>';
                    }
                    echo '<details><summary>Configure selected pilot accounts</summary><form method="post" action="'.h(adminUrl(['tab'=>'settings'])).'">';formToken($csrf,$adminCsrf);
                    echo '<input type="hidden" name="channel" value="'.h($k).'"><input type="hidden" name="mode" value="pilot"><label>Verified subscriber usernames (comma separated, maximum 20)<input name="pilot_users" value="'.h($c['pilots']?implode(', ',array_column($c['pilots'],'username')):'ximoon').'" maxlength="1600" required></label><label class="choice"><input type="checkbox" name="confirm_pilot" value="1" required> I authorize live delivery to these selected pilot accounts only.</label><button name="action" value="sender_control"'.(!$smtpReady?' disabled':'').'>Enable pilot '.h(strtolower($label)).'</button></form></details>';
                    if($c['mode']!=='production'){
                        echo '<details><summary>Activate production delivery</summary><form method="post" action="'.h(adminUrl(['tab'=>'settings'])).'">';formToken($csrf,$adminCsrf);
                        echo '<input type="hidden" name="channel" value="'.h($k).'"><input type="hidden" name="mode" value="production"><label class="choice"><input type="checkbox" name="confirm_production" value="1" required> I authorize live '.h(strtolower($label)).' to all qualifying, verified and consenting subscribers.</label><label class="choice"><input type="checkbox" name="confirm_capacity" value="1" required> I understand that recruitment and verification share a bounded SMTP budget; fresh critical permissions expire after at most six hours and digest plans after their 24-hour delivery window. Capacity estimates are not delivery guarantees.</label><button name="action" value="sender_control"'.(!$smtpReady?' disabled':'').'>Enable production '.h(strtolower($label)).'</button></form></details>';
                    }
                }
                echo '<form method="post" action="'.h(adminUrl(['tab'=>'settings'])).'">';formToken($csrf,$adminCsrf);
                echo '<input type="hidden" name="channel" value="all"><input type="hidden" name="mode" value="paused"><button class="pra-danger" name="action" value="sender_control">Emergency stop — pause all recruitment delivery</button></form><p class="muted">Changing scope invalidates prior queued permissions. An email already accepted by SMTP cannot be recalled. Re-enabling requires a fresh campaign or a future digest slot. Verification remains independent.</p>';
            }
            echo '</section>';finish();
        }
        if($store&&!$preview&&$tab==='history'){
            PlanningAdmin::deliverySummary($sender,time());
            $sp=$sender->page(adminPageNumber('sender_page'));
            echo '<section id="pra-live-deliveries"><h2>Live recruitment delivery history</h2><p>SMTP accepted means the mail server accepted the message, not inbox delivery. Unconfirmed attempts are never retried. <a href="'.h(adminUrl(['tab'=>'history'])).'">Refresh</a></p><div class="scroll"><table><thead><tr><th>Plan / run</th><th>Recipient</th><th>Type</th><th>State</th><th>Updated (UTC)</th><th>Result</th></tr></thead><tbody>';
            foreach($sp['rows'] as $j)echo '<tr><td>#'.h($j['plan_id']).' / <a href="'.h(adminUrl(['tab'=>null,'plan_run'=>$j['run_id']])).'">#'.h($j['run_id']).'</a></td><td>'.h($j['username']).'</td><td>'.h($j['kind']).'</td><td>'.h(str_replace('_',' ',$j['state'])).'</td><td>'.h(gmdate('Y-m-d H:i:s',(int)$j['updated'])).'</td><td>'.h($j['reason']).'</td></tr>';
            echo '</tbody></table></div>';adminPager($sp,'sender_page','Live recruitment delivery history','pra-live-deliveries');echo '</section>';
            $delivery=$store->delivery();$now=time();$dc=$delivery->counts($now);$dp=$delivery->page(adminPageNumber('delivery_page'),$now);
            echo '<section id="pra-delivery-queue"><h2>Recruitment delivery queue</h2><p class="notice">Held staging is separate from live recruitment delivery. Neither staging nor planning-only approval releases an email.</p><dl><dt>Held</dt><dd>'.h($dc['held']).'</dd><dt>Cancelled</dt><dd>'.h($dc['cancelled']).'</dd><dt>Expired</dt><dd>'.h($dc['expired']).'</dd></dl>';
            echo '<details><summary>Advanced queue controls</summary><p>Stage up to 50 current, configured recipients from a completed scheduled digest or a critical run authorized within the last hour. Prefer the campaign or digest workspace for normal staging. Preview, empty, stale and changed plans cannot be staged. Staging is idempotent.</p>';
            echo '<form method="post" action="'.h(adminUrl([],'pra-delivery-queue')).'">';formToken($csrf,$adminCsrf);
            echo '<label>Planning run ID<input type="number" name="run_id" min="1" required'.($planRunId?' value="'.h($planRunId).'"':'').'></label><label class="choice"><input type="checkbox" name="confirm_delivery" value="1" required> Confirm staging or cancellation (no sending)</label><button name="action" value="delivery_stage">Stage held delivery entries</button> <button class="secondary" name="action" value="delivery_cancel">Cancel held entries for run</button></form></details>';
            echo '<h3>Delivery history</h3><div class="scroll"><table><thead><tr><th>Plan / run</th><th>Username</th><th>Type</th><th>State</th><th>Expires (UTC)</th><th>Result</th></tr></thead><tbody>';
            foreach($dp['rows'] as $d)echo '<tr><td>#'.h($d['plan_id']).' / <a href="'.h(adminUrl(['tab'=>null,'plan_run'=>$d['run_id']],'pra-run-details')).'">#'.h($d['run_id']).'</a></td><td>'.h($d['username']).'</td><td>'.h($d['kind']).'</td><td>'.h($d['state']).'</td><td>'.h(gmdate('Y-m-d H:i:s',(int)$d['expires'])).'</td><td>'.h($d['reason']).'</td></tr>';
            echo '</tbody></table></div>';adminPager($dp,'delivery_page','Delivery history','pra-delivery-queue');echo '</section>';
            finish();
        }
        if($store&&!$preview&&in_array($tab,['critical','digests'],true)){
            PlanningAdmin::render($store,$csrf,$adminCsrf,$planRunId?:null,$tab,$webRoot);
            finish();
        }
        if($tab!=='subscribers'){echo '<p>No data available in this view.</p>';finish();}
        echo '<section id="pra-subscribers"><h2>Subscriber registry</h2><p>No email addresses, ciphertext, keys or address hashes are exposed by this interface.</p>';
        if(!$store){echo '<p>No registry data available.</p></section>';finish();}
        $counts=$store->counts();
        echo '<p>Suspended (membership): '.h($counts['suspended_membership']).' · Notifications paused: '.h($counts['paused']).'</p>';
        echo '<p class="muted">Membership reconciliation is available on the technical diagnostics page.</p>';
        echo '<div class="stats"><div><strong>'.h($counts['pending_verification']).'</strong>Pending verification</div><div><strong>'.h($counts['verified_unconfigured']).'</strong>Verified — awaiting configuration</div><div><strong>'.h($counts['active']).'</strong>Active</div><div><strong>'.h($counts['unsubscribed']).'</strong>Unsubscribed</div></div>';
        $search=is_string($_GET['q']??null)?$_GET['q']:'';$page=adminPageNumber('page');
        $listing=$store->list($search,$page,10);
        $page=min($page,max(1,(int)ceil($listing['total']/10)));
        if($page!==$listing['page'])$listing=$store->list($search,$page,10);
        echo '<form class="search" method="get" action="/emailalerts/"><input type="hidden" name="pra_admin" value="1"><input type="hidden" name="tab" value="subscribers"><label>Chess.com username <input name="q" value="'.h($search).'" maxlength="80"></label><button>Search</button></form><p>'.h($listing['total']).' matching subscribers</p><div class="scroll"><table><thead><tr><th>Username / player ID</th><th>Status</th><th>Preferences</th><th>Club memberships</th><th>Updated (UTC)</th></tr></thead><tbody>';
        $clubDb=null;if(!$preview)try{$clubDb=GreenConfig::core();}catch(Throwable){}
        foreach($listing['rows'] as $row){
            $clubStatus='Unavailable';if($clubDb&&$row['player_id']!==null)try{$clubStatus=\P2K\Green\PlayerClubMemberships::status($clubDb,(string)$row['player_id'],time());}catch(Throwable){}
            echo '<tr><td><a href="'.h(adminUrl(['q'=>$search,'page'=>$page,'user'=>$row['record_key'],'history_page'=>null],'pra-subscription-history')).'">'.h($row['username']).'</a><br><small>'.h($row['player_id']??'Legacy — not yet bound').'</small></td><td>'.h(labelStatus($row['status'])).'</td><td>'.h($row['configured']?prefText($row['preferences']):'Not configured').'</td><td>'.h($clubStatus).'</td><td>'.h($row['updated_at']).'</td></tr>';
        }
        echo '</tbody></table></div>';
        adminPager($listing,'page','Subscriber registry','pra-subscribers');
        echo '</section>';
        if(is_string($_GET['user']??null)&&$_GET['user']!==''){
            $row=$store->own($_GET['user']);
            if($row){
                echo '<section id="pra-subscription-history"><h2>'.h($row['username']).' — subscription history</h2><p><a href="'.h(adminUrl(['user'=>null,'history_page'=>null],'pra-subscribers')).'">Close subscriber details</a></p><p>'.h($row['configured']?prefText($row['preferences']):'Not configured').'</p><p>Consent: '.h($row['consent_version']).' · '.h($row['consented_at']).' UTC</p>';
                echo '<p>Chess.com player ID: '.h($row['player_id']??'Legacy — not yet bound').'</p>';
                if(!$preview&&$row['player_id']!==null&&$row['status']!=='unsubscribed'){
                    echo '<form method="post" action="'.h(adminUrl(['user'=>$row['record_key']],'pra-subscription-history')).'">';formToken($csrf,$adminCsrf);
                    echo '<input type="hidden" name="record_key" value="'.h($row['record_key']).'"><button name="action" value="simulate">Simulate recruitment recommendations</button></form>';
                }
                if($simulation!==null&&($_POST['record_key']??'')===$row['record_key']){
                    echo '<h3>Digest dry run</h3><p>'.h($simulation['reason']).'</p>';
                    if($simulation['context']){
                        $ctx=$simulation['context'];$cnt=$simulation['counts'];
                        echo '<p><strong>'.h($ctx['username']).'</strong> · Daily '.h($ctx['classical']).' · Chess960 '.h($ctx['chess960']).' · Ratings checked '.h($ctx['ratingCheckedAt']).'</p>';
                        echo '<p class="muted">Window: '.h($ctx['from']).' → '.h($ctx['until']).'<br>UTC: '.h($ctx['fromUtc']).' → '.h($ctx['untilUtc']).'<br>'.h(prefText($ctx['preferences'])).'</p>';
                        echo '<div class="stats pra-simulation-stats">';
                        foreach(['total'=>'Upcoming matches','radar_priority'=>'Radar priority (same snapshot)','qualifying'=>'PRA qualifying','included'=>'Included in digest','provisional'=>'Radar candidates awaiting verification','withheld'=>'Other unresolved matches','excluded'=>'Excluded'] as $key=>$label)echo '<div><strong>'.h($cnt[$key]).'</strong>'.h($label).'</div>';
                        echo '</div><p class="muted">Green acquisition target: '.h($ctx['freshnessTargetSeconds']===null?'Unavailable':round($ctx['freshnessTargetSeconds']/60,1).' min').' · '.h($cnt['refresh_overdue']).' observations beyond that target. Recruitment delivery still requires match verification within 24 hours and ratings within 72 hours. No new acquisition is triggered.</p>';
                    }
                    if($simulation['matches'])echo '<h4>Selected digest matches</h4>';
                    echo '<div data-pra-paginate="Selected digest matches">';
                    foreach($simulation['matches'] as $m)echo '<article class="event"><strong><a href="'.h($m['url']).'">'.h($m['name']).'</a></strong><p>'.h($m['opponentName']).' · '.h($m['localTime']).'</p><p>'.h($m['reason']).'</p></article>';
                    echo '</div>';
                    if($simulation['provisional']){
                        echo '<h4>Radar candidates awaiting verification</h4><p class="muted">These are competitive matches under the same Radar model, but cannot yet qualify for a future email. Absent optional rating and team-size restrictions use the same defaults as the Radar. Only genuine data-quality blockers remain.</p>';
                        echo '<div data-pra-paginate="Radar candidates">';
                        foreach($simulation['provisional'] as $m)echo '<article class="event"><strong><a href="'.h($m['url']).'">'.h($m['name']).'</a></strong><p>'.h($m['localTime']).' · '.h($m['reason']).'</p><p>Awaiting: '.h(implode('; ',$m['blockers'])).'</p></article>';
                        echo '</div>';
                    }
                    if($simulation['diagnostics']){
                        echo '<details class="pra-diagnostics"><summary>Exclusion reasons and complete Radar comparison ('.h(count($simulation['diagnostics'])).' matches)</summary><p class="muted">Reason counts may overlap; the match totals above are mutually exclusive. Current-name Radar priority is calculated before preferences and historical-alias exclusion, using the selected digest window; the public Radar remains seven days. Missing upper rating limits mean open rating; missing upper team sizes mean unlimited. Missing minimum restrictions mean no minimum. Defaulted values are identified below.</p><div class="scroll"><table><thead><tr><th>Reason</th><th>Matches</th></tr></thead><tbody data-pra-paginate="Exclusion reason counts">';
                        foreach($simulation['reasonCounts'] as $why=>$count)echo '<tr><td>'.h($why).'</td><td>'.h($count).'</td></tr>';
                        echo '</tbody></table></div><div class="scroll"><table class="pra-comparison"><thead><tr><th>Match / start</th><th>Radar priority</th><th>PRA result / reasons</th><th>Rating and lineup facts</th><th>Last verified</th></tr></thead><tbody data-pra-paginate="Match diagnostics">';
                        foreach($simulation['diagnostics'] as $m){
                            $min=$m['minimumPlayers']===0?'None':$m['minimumPlayers'];
                            $max=$m['maximumPlayers']===0?'Unlimited':$m['maximumPlayers'];
                            if($m['defaultMinimumPlayers'])$min.=' (default)';
                            if($m['defaultUnlimitedPlayers'])$max.=' (default)';
                            $range=$m['ratingRange'].($m['defaultOpenRating']?' (default)':'');
                            $label=match($m['state']){'qualifying'=>!empty($m['included'])?'Included in digest':'Qualifying — beyond digest limit','provisional'=>'Awaiting verification','withheld'=>'Unresolved data',default=>'Excluded'};
                            echo '<tr><td><a href="'.h($m['url']).'">'.h($m['name']).'</a><br>'.h($m['localTime']).'<br>'.h($m['category']).' · '.h($m['variant']).' · '.h($m['timeControl']).'</td><td>'.($m['radarPriority']?'Yes':'No').'<br><small>'.h($m['radarReason']).'</small></td><td><strong>'.h($label).'</strong><br>'.h(implode('; ',$m['reasons'])).'</td><td>'.h($m['rating']??'Unknown').' / '.h($range).'<br>'.h($m['oursCount']).' vs '.h($m['opponentCount']).' registered<br>Min '.h($min).' · Max '.h($max).'</td><td>'.h($m['lastVerifiedAt']).'<br>'.h($m['ageSeconds']===null?'Unknown':round($m['ageSeconds']/3600,1).' h old').($m['refreshOverdue']?' · beyond acquisition target':'').'</td></tr>';
                        }
                        echo '</tbody></table></div></details>';
                    }
                }
                echo '<h3 id="pra-consent-events">Subscription events</h3>';
                $history=$store->historyPage($row['record_key'],adminPageNumber('history_page'));
                foreach($history['rows'] as $event){
                    echo '<article class="event"><strong>'.h(str_replace('_',' ',$event['kind'])).'</strong><p>'.h($event['at']).' · '.h($event['actor']).'</p>';
                    foreach(['before'=>'Before','after'=>'After'] as $key=>$label){$v=$event[$key];if($v)echo '<p><b>'.h($label).':</b> '.h($v['username']??'').' · '.h(labelStatus($v['status'])).' · '.h(($v['configured']??true)?prefText($v['preferences']):'Not configured').'</p>';}
                    echo '</article>';
                }
                adminPager($history,'history_page','Subscription events','pra-consent-events',['user'=>$row['record_key']]);
                echo '</section>';
            }
        }
        finish();
    }
    if($pauseFallback){
        pageStart('Personal Recruitment Alerts',true);
        memberFeedback('pause_notifications',$message,http_response_code()>=500?'warning':(http_response_code()>=400?'error':'success'));memberReceipt('pause_notifications');
        echo '<p><a href="/emailalerts/">Return to subscription configuration</a></p>';finish();
    }
    $withdrawal=$post&&($_POST['action']??'')==='unsubscribe';
    $own=(!$withdrawal&&$store)?$store->own($recordKey):null;
    $p=$own['preferences']??Registry::defaults();
    pageStart('Personal Recruitment Alerts',true);
    echo '<p class="pra-identity">Signed in as <strong>'.h($user).'</strong> · <a href="/app/">Return to dashboard</a></p>';
    echo '<p class="pra-intro">Receive personalized recommendations for matches where your participation can make a difference. <a href="/guides/?guide=recruitment-alerts">Read the illustrated guide.</a></p>';
    if($preview)echo '<p class="notice">Candidate preview: no access to the production registry and no writes.</p>';
    $feedbackAction=$post&&is_string($_POST['action']??null)?$_POST['action']:'';
    if($message!==''){
        $status=http_response_code();$state=$status>=500?'warning':($status>=400?'error':'success');
        if(in_array($feedbackAction,['save','register_email','request_verification','confirm_verification','unsubscribe','pause_notifications','resume_notifications'],true)){
            memberFeedback($feedbackAction,$message,$state);
        }else echo '<p class="notice" role="status">'.h($message).'</p>';
    }
    if($own&&!in_array($own['status'],['active','paused'],true))echo '<p class="pra-status">Status: <strong>'.h(labelStatus($own['status'])).'</strong></p>';
    if(!$preview&&$own&&in_array($own['status'],['active','paused'],true)){
        $isPaused=$own['status']==='paused';$action=$isPaused?'resume_notifications':'pause_notifications';
        [$busy]=memberActionLabels($action);
        echo '<form class="pra-notification-toggle" method="post" action="/emailalerts/">';formToken($csrf);
        echo '<input type="hidden" name="revision" value="'.h($own['revision']).'"><div class="pra-notification-description"><strong>Recruitment notifications</strong><span class="pra-notification-state'.($isPaused?' is-paused':'').'">'.($isPaused?'Paused':'Enabled').'</span>';
        if($isPaused)echo '<p class="muted">Your verified email and preferences are preserved.</p>';
        else{
            $memberSender=$store->sender();$memberLedger=$store->planning();
            if($p['frequency']==='critical'){
                echo '<p class="pra-next-digest">Administrator-triggered critical alerts only'.($memberSender->recipientAllowed('critical',$recordKey)?'':' · Delivery not currently enabled').'</p>';
            }else{
                $due=Planner::nextUnconsumedDue($own,time(),$memberLedger);
                if($due!==null){
                    $local=(new DateTimeImmutable('@'.$due))->setTimezone(new DateTimeZone($p['timezone']?:'UTC'))->format('D, j M Y H:i T');
                    echo '<p class="pra-next-digest">Next scheduled digest: <time datetime="'.h(gmdate(DATE_ATOM,$due)).'" data-pra-member-due>'.h($local).'</time></p>';
                }
                if(!$memberLedger->automatic()||!$memberSender->recipientAllowed('digest',$recordKey))echo '<p class="muted">Digest delivery is not currently enabled for your account.</p>';
            }
        }
        echo '</div><button type="submit" class="pra-notification-switch" role="switch" aria-label="Recruitment notifications" aria-checked="'.($isPaused?'false':'true').'" name="action" value="'.h($action).'" data-pra-action="1" data-pra-busy="'.h($busy).'" title="'.($isPaused?'Resume notifications':'Pause notifications').'">'.($isPaused?'Resume notifications':'Pause notifications').'</button>';
        memberReceipt('pause_notifications');memberReceipt('resume_notifications');echo '</form>';
    }
    else echo '<span id="praNewSubscription" hidden></span>';
    // POST withdrawal deliberately skips Green; never render preferences afterwards
    // without going through the normal membership gate on a fresh GET.
    if(!$preview&&$post&&($_POST['action']??'')==='unsubscribe'){
        memberReceipt('unsubscribe');echo '<p><a href="/emailalerts/">Return to subscription configuration</a></p>';finish();
    }
    $canSave=!$preview&&$diag['enrollment_enabled'];
    if(!$preview&&!$diag['enrollment_enabled'])echo '<p>Enrollment is currently paused.</p>';
    $verified=$own&&in_array($own['status'],['active','verified_unconfigured','paused'],true);
    $pending=$own&&$own['status']==='pending_verification';
    $canRegister=$canSave&&$transportStatus==='Ready — manual pilot only';
    if($verified){
    memberReceipt('confirm_verification');
    if($own['status']==='verified_unconfigured')echo '<p class="notice">Email address verified. Save your notification preferences to complete registration.</p>';
    echo '<form method="post" action="/emailalerts/" autocomplete="off">';formToken($csrf);
    echo '<input type="hidden" name="revision" value="'.h($own['revision']).'"><fieldset class="pra-preferences"'.($canSave?'':' disabled').'><legend>Notification preferences</legend><div class="pra-pref-grid"><div class="pra-pref-column"><h2>Reporting frequency</h2><div class="pra-frequency-choices">';
    foreach(['daily'=>'Daily digest','weekly'=>'Weekly digest','critical'=>'Administrator-triggered critical calls only'] as $v=>$label)radio('frequency',$v,$label,$p['frequency']);
    echo '</div>';
    [$days,$hour]=Planner::schedule($p);if(!$days)$days=range(1,7);
    echo '<details class="pra-advanced-schedule" id="praAdvancedSchedule"><summary>Advanced scheduling <span class="muted" id="praScheduleSummary">'.h(Planner::scheduleLabel($p)).'</span></summary>';
    radio('frequency','custom','Custom schedule',$p['frequency']);
    echo '<div class="pra-days">';foreach(['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $i=>$day)check('digest_days[]',(string)($i+1),$day,in_array($i+1,$days,true));echo '</div><label>Preferred local hour <select name="digest_hour" id="praDigestHour">';
    for($i=0;$i<24;$i++)echo '<option value="'.$i.'"'.($hour===$i?' selected':'').'>'.sprintf('%02d:00',$i).'</option>';
    echo '</select></label><p class="muted">Same local hour on each selected day. Actual delivery may follow shortly after.</p></details>';
    check('critical','1','Also receive administrator-triggered critical calls with digests',$p['critical']);
    echo '<h2>Match categories</h2><div class="pra-inline-choices">';
    foreach(['league'=>'League only','all'=>'League and friendly','friendly'=>'Friendly only'] as $v=>$label)radio('category',$v,$label,$p['category']);
    echo '</div><h2>Chess variants</h2><div class="pra-inline-choices">';check('variants[]','standard','Standard',in_array('standard',$p['variants'],true));check('variants[]','chess960','Chess960',in_array('chess960',$p['variants'],true));
    echo '</div></div><div class="pra-pref-column"><h2>Time controls</h2>';check('all_times','1','All Daily time controls',$p['all_times']);
    echo '<details id="praTimeControls"'.($p['all_times']?'':' open').'><summary>Select time controls</summary><div class="choices">';foreach(Registry::CONTROLS as $t)check('time_controls[]',(string)$t,$t.($t===1?' day':' days').'/move',$p['all_times']||in_array($t,$p['time_controls'],true));echo '</div></details>';
    echo '<h2>Time zone</h2><div class="pra-timezone-picker"><label for="praTimezone">Preferred time zone</label><select name="timezone" id="praTimezone"><option value="" data-country="" data-aliases="UTC GMT" data-offset="0">No preference — UTC</option>';
    $tzNow=time();
    foreach(array_unique(array_merge(DateTimeZone::listIdentifiers(),$p['timezone']!==''?[$p['timezone']]:[])) as $tz){
        $zone=new DateTimeZone($tz);$date=new DateTimeImmutable('@'.$tzNow);$offset=$zone->getOffset($date);$location=$zone->getLocation();
        $aliases=array_unique(array_column($zone->getTransitions($tzNow-370*86400,$tzNow+370*86400)?:[],'abbr'));
        echo '<option value="'.h($tz).'" data-country="'.h($location['country_code']??'').'" data-aliases="'.h(implode(' ',$aliases)).'" data-offset="'.h($offset/60).'"'.($p['timezone']===$tz?' selected':'').'>'.h($tz).' · UTC'.h($date->setTimezone($zone)->format('P')).'</option>';
    }
    echo '</select></div><script defer src="/assets/js/pages/emailalerts-timezone.js?v=2.16.12-pra-g31"></script><p class="muted">Match times use this time zone, including daylight-saving changes.</p></div></div>';
    deliveryOptions($p);
    echo '<div class="pra-preference-actions"><p class="muted">Saving confirms your notification preferences. You may unsubscribe at any time.</p>';
    memberButton('save','Save subscription preferences');echo '</div></fieldset></form>';
    }
    if(($own['status']??'')==='paused')echo '<p class="muted">Resume notifications before replacing your verified email address.</p>';
    else{
    if($pending||$verified)echo '<details class="pra-email-change"'.($feedbackAction==='register_email'&&($GLOBALS['praMemberFeedback']['state']??'')!=='success'?' open':'').'><summary>Change email address</summary>';
    else echo '<section><h2>Register your email address</h2><p>Verify your email address before configuring notifications.</p>';
    if(!$canRegister)echo '<p class="notice">Email registration is currently paused.</p>';
    echo '<form method="post" action="/emailalerts/" autocomplete="off">';formToken($csrf);
    echo '<input type="hidden" name="revision" value="'.h($own['revision']??0).'"><fieldset'.($canRegister?'':' disabled').'><label>'.(($own['email_set']??false)?'Replace saved email address':'Email address').'<input type="email" name="email" maxlength="254" autocomplete="off" required></label>';
    echo '<p class="privacy"><strong>Privacy:</strong> Your email address is stored using authenticated encryption and is never displayed to club administrators. Only the protected mail transport needs to decrypt it. Authorized server operators and the mail provider may have technical access. Your username, preferences, consent and subscription change history are visible to authorized club administrators. You can unsubscribe at any time.</p>';
    check('consent','1','I consent to storing my email address and notification preferences for personalized recruitment alerts from Promote to King.',false);
    // Registration success moves to the verification step; do not hide its receipt in a folded form.
    if($pending&&($GLOBALS['praMemberFeedback']['action']??'')==='register_email'&&($GLOBALS['praMemberFeedback']['state']??'')==='success'){
        $registrationReceipt=memberFeedbackTake('register_email');
    }
    memberButton('register_email',$pending||$verified?'Change and verify email':'Register and verify email');echo '</fieldset></form>';
    echo $pending||$verified?'</details>':'</section>';}

    if(!$preview&&($_GET['verify']??'')==='1'&&!$post){
        echo '<p id="praVerificationNotice" class="notice" role="status">Checking verification link for the signed-in account. If it cannot be used, reopen the email or enter the code manually.</p>';
        if(!$own||$own['status']!=='pending_verification')echo '<script defer src="/assets/js/pages/emailalerts-verification.js?v=2.16.11-pra-e2-ui"></script>';
    }
    if($own&&$own['status']==='pending_verification'&&!$preview){
        $v=$store->verificationStatus($recordKey);$state=$v['state']??'not_requested';
        echo '<section><h2>Verify your email address</h2>';
        if(isset($registrationReceipt)){ $GLOBALS['praMemberFeedback']=$registrationReceipt;memberReceipt('register_email'); }
        if(($GLOBALS['praMemberFeedback']['action']??'')==='request_verification'&&($GLOBALS['praMemberFeedback']['state']??'')==='success')memberReceipt('request_verification');
        echo '<p>Verification request: '.h(str_replace('_',' ',$state)).'. Recruitment delivery remains disabled.</p>';
        if($state==='queued'||$state==='sending')echo '<p>Your verification email is being processed. Open the link in the message when it arrives.</p>';
        elseif($state==='sent')echo '<p>Verification email accepted by the mail server. Check your inbox and spam folder and open the verification link.</p>';
        elseif($state==='not_requested')echo '<p>Your previously registered address is awaiting its initial verification request.</p>';
        else echo '<p>The previous verification request is no longer usable. You can request a new email.</p>';
        if($transportStatus==='Ready — manual pilot only'&&$diag['enrollment_enabled']){
            if(!in_array($state,['queued','sending'],true)){
                echo '<form method="post" action="/emailalerts/">';formToken($csrf);memberButton('request_verification',$state==='not_requested'?'Request verification email':'Resend verification email');echo '</form>';
            }
            echo '<p>'.($verificationWorker['enabled']?'The automatic worker processes queued requests when resources are available.':'Automatic sending is paused. A server operator can release the request.').' Resending is subject to the existing cooldown.</p>';
        }else echo '<p>Verification requests are currently paused.</p>';
        echo '<form method="post" action="/emailalerts/">';formToken($csrf);
        memberReceipt('request_verification');
        echo '<label>Verification code<input id="praVerificationCode" name="verification_code" type="text" autocomplete="off" required maxlength="64" pattern="[a-f0-9]{64}"></label>';memberButton('confirm_verification','Confirm email address','id="praConfirmVerification"');echo '</form><script defer src="/assets/js/pages/emailalerts-verification.js?v=2.16.11-pra-e2-ui"></script></section>';
    }
    if($own&&$own['status']!=='unsubscribed'&&!$preview){
        echo '<section class="pra-unsubscribe"><div><h2>Unsubscribe</h2><p>Stop future recruitment notifications and remove your stored address. The non-email subscription history is retained.</p></div><form method="post" action="/emailalerts/">';formToken($csrf);
        memberButton('unsubscribe','Unsubscribe and remove email','class="secondary"');echo '</form></section>';
    }
    // A changed subscription state may remove the originating control. Keep
    // the server's receipt visible rather than dropping an unmatched result.
    if(isset($GLOBALS['praMemberFeedback']))memberReceipt($GLOBALS['praMemberFeedback']['action']);
    finish();
}catch(ApiException $e){notice(match($e->errorCode){
    'ORIGIN_REQUIRED','ORIGIN_NOT_ALLOWED'=>'The request origin could not be validated. Open the page from the dashboard.',
    'CSRF_VALIDATION_FAILED','OAUTH_CSRF'=>'The session verification expired. Reload the page before saving.',
    'ADMIN_AUTH_FAILED'=>'The authenticated Chess.com account is not authorized to administer this registry.',
    'ADMIN_SESSION_REQUIRED'=>'A secured administrator session is required. Open Administration and reconnect.',
    default=>'A secured Chess.com session is required for this action. Return to the dashboard and sign in again.'
},$e->httpStatus);}
catch(InvalidArgumentException $e){notice($e->getMessage(),400);}
catch(\Throwable){notice('Recruitment Alerts are temporarily unavailable. No email was sent.',503);}
