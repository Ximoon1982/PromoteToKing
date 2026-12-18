<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use P2K\Green\GreenConfig;

/** Existing OAuth/admin/CSRF gate in the page is the only entry point. */
final class PlanningAdmin
{
    private static function startForm(string $csrf,string $adminCsrf,array $hidden=[],?int $id=null):void
    {
        echo '<form method="post" action="'.\h(\adminUrl($id?['plan_run'=>$id]:[])).'">';
        \formToken($csrf,$adminCsrf);
        foreach($hidden as $key=>$value)echo '<input type="hidden" name="'.\h($key).'" value="'.\h($value).'">';
    }
    private static function action(string $action,string $label,string $csrf,string $adminCsrf,array $hidden=[],?int $id=null):void
    {
        self::startForm($csrf,$adminCsrf,$hidden,$id);
        $secondary=in_array($action,['plan_review','plan_cancel','plan_automatic'],true);
        echo '<button'.($secondary?' class="secondary"':'').($action==='plan_cancel'?' data-pra-confirm="Cancel this planning run and any remaining queued or held deliveries?"':'').' name="action" value="'.\h($action).'">'.\h($label).'</button></form>';
    }
    private static function time(int $ts):string{return gmdate('Y-m-d H:i:s',$ts).' UTC';}
    private static function kind(string $kind):string
    {return match($kind){'digest'=>'Scheduled digests','digest_preview'=>'Digest preview now','critical'=>'Critical campaign',default=>$kind};}
    private static function status(string $s):string
    {return match($s){'preview_pending'=>'Pending verification — preview only','preview_active'=>'Verified subscriber — preview only','candidate'=>'Verified subscriber — awaiting approval','planned'=>'Planned — delivery disabled','empty'=>'No qualifying matches — no digest','previewed'=>'Audience preview complete','authorizing'=>'Revalidating authorized audience','reviewing'=>'Revalidating existing plans','authorized'=>'Planning authorized','building'=>'Building audience','completed'=>'Planning complete','cancelled'=>'Cancelled',default=>$s};}
    private static function previewable(array $row):bool
    {return $row['matches']&&in_array($row['status'],['preview_pending','preview_active','candidate','planned'],true);}
    /** Cached presentation metadata only. No gateway or profile refresh. */
    private static function logos(array $matches):array
    {
        try{
            require_once __DIR__.'/MessageAssets.php';
            return MessageAssets::logos($matches,GreenConfig::core(),\P2K\TeamPoints\PublicReadDatabase::core());
        }catch(\Throwable){return [];}
    }
    public static function preview(Registry $registry,int $runId,int $planId,string $format,string $webRoot):never
    {
        require_once __DIR__.'/MessageRenderer.php';
        $ledger=$registry->planning();
        try{$run=$ledger->run($runId);$row=$ledger->plan($runId,$planId);}catch(\InvalidArgumentException){\notice('Message preview unavailable.',404);}
        if(!$row||$run['status']==='cancelled'||!self::previewable($row))\notice('Message preview unavailable.',404);
        $subscriber=$registry->own($row['record_key']);
        if(!$subscriber||!$subscriber['email_set']||!$subscriber['consent_version']||!in_array($subscriber['status'],['active','pending_verification'],true)||$subscriber['revision']!==(int)$row['revision'])\notice('Subscription changed. Create a fresh planning preview.',409);
        $kind=$run['kind']==='critical'?'critical':$subscriber['preferences']['frequency'];
        if(!in_array($format,['html','text'],true)||!in_array($kind,['critical','daily','weekly','custom'],true))\notice('Message preview unavailable.',400);
        $matches=$row['matches'];
        if($kind==='critical'&&$run['status']==='previewed'&&$row['status']==='candidate'&&$registry->sender()->recipientAllowed('critical',$row['record_key'])){
            $matches=$registry->sender()->removeRecent($row['record_key'],$matches,time());
            if(!$matches)\notice('All selected matches for this recipient were called in critical alerts in the last 24 hours. No live email is currently expected.',409);
        }
        require_once __DIR__.'/MessageImages.php';
        $message=$format==='html'
            ?MessageImages::renderPreview($webRoot,$kind,$subscriber['username'],$matches,$run['message'],self::logos($matches))
            :MessageRenderer::render($kind,$subscriber['username'],$matches,$run['message'],[],null,false);
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data: https://images.chess.com https://images.chesscomfiles.com; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        header('Content-Type: '.($format==='text'?'text/plain':'text/html').'; charset=utf-8');
        echo $message[$format];exit;
    }
    /** Display only synchronized Green facts and the shared browser analyzer model.
     * No additional acquisition; no registered usernames leave the server. */
    private static function picker(Registry $registry,string $csrf,string $adminCsrf,?array $draft=null):void
    {
        try{
            $now=time();$catalog=(new Planner($registry,GreenConfig::core()))->catalogue($now);
            $details=array_column($catalog['details'],null,'matchId');
            $selected=array_map('strval',$draft['selection']??[]);
            echo '<h3 id="pra-campaign-selection">1. Select matches</h3><p>Choose up to ten matches starting within seven days. Only members opting into critical calls and competitively relevant to the selected matches can qualify.</p>';
            if($draft)echo '<p class="notice">Editing creates a fresh audience preview and cancels the previous unapproved preview when submitted.</p>';
            self::startForm($csrf,$adminCsrf,['kind'=>'critical']+($draft?['replace_preview'=>(int)$draft['id']]:[]));
            echo '<div class="pra-picker-controls"><label>Search matches<input type="search" data-pra-search placeholder="Match ID, name, opponent, club slug or URL"></label><label>Category<select aria-label="Category" data-pra-category><option value="all">All matches</option><option value="league">League</option><option value="friendly">Friendly</option></select></label><label>Sort by<select aria-label="Sort by" data-pra-sort><option value="win-low">Lowest win probability</option><option value="win-high">Highest win probability</option><option value="start">Starting soonest</option><option value="shortage">Largest player shortage</option><option value="name">Match name</option></select></label><label>Variant<select aria-label="Variant" data-pra-variant><option value="all">All variants</option><option value="standard">Standard</option><option value="chess960">Chess960</option><option value="unknown">Unknown</option></select></label><label>Maximum rating<select aria-label="Maximum rating" data-pra-rating><option value="all">All rating limits</option><option value="open">Open</option><option value="1000">Up to 1000</option><option value="1200">Up to 1200</option><option value="1400">Up to 1400</option><option value="1600">Up to 1600</option><option value="1800">Up to 1800</option><option value="other">Other capped</option><option value="unknown">Unknown</option></select></label><label>Time control<select aria-label="Time control" data-pra-control><option value="all">All time controls</option>';
            foreach([1,2,3,4,5,7,10,14] as $days)echo '<option value="'.\h($days*86400).'">'.\h($days).' d/m</option>';
            echo '<option value="other">Other / unknown</option></select></label><label>Starts within<select aria-label="Starts within" data-pra-start><option value="all">Seven days</option><option value="24">24 hours</option><option value="48">48 hours</option><option value="72">72 hours</option></select></label><label class="choice"><input type="checkbox" data-pra-selected-only> Show selected only</label><label class="choice"><input type="checkbox" data-pra-show-locked> Show locked matches</label></div>';
            echo '<p class="muted">Win probability is for the current eligible paired lineup, using the same model as Analyze Match. Missing ratings permit an indicative estimate from rated players only. Incomplete roster evidence, stale, empty or oversized lineups have no estimate. Locked matches cannot be selected. Times use your browser time zone (UTC fallback).</p>';
            echo '<div class="scroll"><table class="pra-match-table"><thead><tr><th>Match / opponent</th><th>Start / category</th><th>Registration / rating</th><th>P2K win</th></tr></thead><tbody data-pra-paginate="Critical campaign matches" data-pra-match-picker="1" data-now="'.\h($now).'">';
            foreach($catalog['matches'] as $m){
                $d=$details[$m['matchId']]??[];$ours=(int)($d['oursCount']??0);$other=(int)($d['opponentCount']??0);
                $variant=\P2K\Widgets\RecruitmentNeed::variant($d)??'unknown';$seconds=\P2K\Widgets\RecruitmentNeed::seconds($d['timeControl']??null);
                $min=max(0,(int)($d['minRating']??0));$max=max(0,(int)($d['maxRating']??0));$maxPlayers=max(0,(int)($d['maximumPlayers']??0));
                $ratingKnown=($d['maxRatingKnown']??false)||$max===0;
                $cap=!$ratingKnown?'unknown':($max===0?'open':(in_array($max,[1000,1200,1400,1600,1800],true)?(string)$max:'other'));
                $ratingText=!$ratingKnown?'Unknown rating limit':($min?($min.'–'.($max?:'open')):($max?'U'.$max:'Open'));
                $stamp=empty($d['lastVerifiedAt'])?false:strtotime((string)$d['lastVerifiedAt'].' UTC');
                $locked=($d['locked']??null)===true;$unknownLock=($d['locked']??null)===null;
                $or=$d['oursRatings']??[];$tr=$d['opponentRatings']??[];
                $missing=count($or)!==$ours||count($tr)!==$other;
                $why=match(true){
                    $other===0=>'No opposing players',
                    $ours===0=>'No P2K players',
                    $stamp===false||$stamp>$now+60=>'Verification time unavailable',
                    $stamp<$now-86400=>'Stale snapshot',
                    empty($d['verified'])||empty($d['rosterComplete'])=>'Incomplete roster',
                    !$or||!$tr=>'Missing ratings',
                    !$ratingKnown||($max>0&&$min>$max)=>'Unknown/conflicting rating limit',
                    min(count($or),count($tr),$maxPlayers?:PHP_INT_MAX)>2048=>'Lineup too large',
                    default=>'No eligible boards'
                };
                $good=$why==='No eligible boards';
                $model=$good?json_encode(['ours'=>$or,'other'=>$tr,'settings'=>['min_rating'=>$min,'max_rating'=>$max,'max_team_players'=>$maxPlayers]],JSON_THROW_ON_ERROR):'';
                $need=\P2K\Widgets\RecruitmentNeed::forPlayer($m,$d,null,$now);
                $recruitment=$locked?'Registration locked':($unknownLock?'Lock status unknown':(empty($d['verified'])||$stamp===false||$stamp<$now-86400||$missing?'Evidence incomplete — sending withheld':(string)$need['reason']));
                $oddsNote=$missing&&$good?'Indicative: '.(count($or)+count($tr)).'/'.($ours+$other).' ratings known':'';
                $verifiedTime=$stamp!==false?self::time($stamp):'Unknown';
                $opponent=(string)($m['opponentName']??'Opponent');$opponentUrl=(string)($m['opponentUrl']??'');
                $slug='';if(preg_match('~^https://(?:www\.)?chess\.com/(?:club|club/home)/([^/?#]+)~i',$opponentUrl,$match))$slug=rawurldecode($match[1]);
                $search=implode(' ',[$m['matchId'],$m['name'],$opponent,$slug,$opponentUrl,$m['url'],Registry::CLUB,'Promote to King']);
                $shortage=max(0,min(max((int)($d['minimumPlayers']??0),$other),$maxPlayers?:PHP_INT_MAX)-$ours);
                echo '<tr'.($locked?' hidden':'').' data-locked="'.($locked?'1':'0').'" data-search="'.\h($search).'" data-name="'.\h($m['name']).'" data-category="'.\h($m['category']).'" data-variant="'.\h($variant).'" data-rating="'.\h($cap).'" data-control="'.\h($seconds??'other').'" data-start="'.\h($m['startTime']).'" data-shortage="'.\h($shortage).'" data-model="'.\h($model).'"><td><label class="choice"><input type="checkbox" name="matches[]" value="'.\h($m['matchId']).'"'.($locked?' disabled':(in_array((string)$m['matchId'],$selected,true)?' checked':'')).'> <span>'.\h($m['name']).'<br><small>'.\h($opponent).' · #'.\h($m['matchId']).'</small></span></label><a target="_blank" rel="noopener" href="'.\h($m['url']).'">Match</a> · <a target="_blank" rel="noopener" href="/AnalyzeMatch.html?match='.\h($m['matchId']).'&amp;club=promote-to-king">Analyze</a></td><td><time datetime="'.\h(gmdate(DATE_ATOM,(int)$m['startTime'])).'" data-pra-local-time>'.\h(self::time((int)$m['startTime'])).'</time><br>'.\h(ucfirst($m['category'])).' · '.\h($variant==='chess960'?'Chess960':ucfirst($variant)).'</td><td>'.\h($ours).' vs '.\h($other).' · '.\h($ratingText).'<br><small>'.\h($seconds&&$seconds%86400===0?($seconds/86400).' d/m':'Other time control').($shortage?' · shortage '.\h($shortage):'').'</small><br><small>'.\h($recruitment).'</small></td><td><span data-pra-win>'.\h($why).'</span>'.($oddsNote!==''?'<br><small>'.\h($oddsNote).'</small>':'').'<br><small>Verified '.\h($verifiedTime).'</small></td></tr>';
            }
            echo '</tbody></table></div><h3>2. Write message</h3><label>Administrator message (optional, plain text, maximum 1000 bytes)<textarea name="campaign_message" rows="3" maxlength="1000">'.\h($draft['message']??'').'</textarea></label><button name="action" value="plan_start">Preview eligible players</button></form>';
        }catch(\Throwable){echo '<p>Green match catalogue unavailable. No campaign was created.</p>';}
    }
    private static function recipientTable(array $listing,array $run,int $selected,string $page,string $label,string $anchor,bool $critical,SenderStore $sender):void
    {
        if(!$listing['rows'])echo '<p>No eligible recipients in this view.</p>';
        else{
            echo '<div class="scroll"><table><thead><tr><th>Username</th><th>State</th><th>Matches and reasons</th></tr></thead><tbody>';
            foreach($listing['rows'] as $row){
                $eligible=in_array($row['status'],['candidate','planned'],true);
                $labelText=self::status($row['status']);$recent=[];$live=false;$remaining=count($row['matches']);
                $delivery=$sender->planDeliveryState((int)$row['id']);
                if($delivery!==null)$labelText=match($delivery){'accepted'=>'SMTP accepted','queued'=>'Queued for live delivery','sending'=>'Sending','not_confirmed'=>'Delivery not confirmed','cancelled'=>'Delivery cancelled','expired'=>'Delivery expired',default=>$labelText};
                elseif(!$critical&&$row['status']==='planned'&&$run['kind']==='digest'&&$sender->canAdmitPlan((int)$row['id'],time()))$labelText='Planned — awaiting live admission';
                if($critical&&$eligible&&$delivery===null){
                    $channel=$sender->controls()['critical'];
                    $live=$sender->recipientAllowed('critical',$row['record_key']);
                    $labelText=$live?($channel['mode']==='pilot'?'Eligible pilot recipient':'Eligible live recipient'):($channel['enabled']?'Eligible — outside current live scope':'Eligible — delivery paused');
                    if($run['status']==='previewed'){
                        $recent=$sender->recentAttempts($row['record_key'],time());
                        $remaining=count(array_filter($row['matches'],static fn($m)=>!isset($recent[(string)$m['matchId']])));
                        if($remaining<count($row['matches']))$labelText.=$remaining?' — some matches recently attempted':' — all matches recently attempted';
                    }
                }
                echo '<tr><td>'.\h($row['username']).'</td><td>'.\h($labelText).($eligible||$row['reason']===$labelText?'':'<br><small>'.\h($row['reason']).'</small>').'</td><td>';
                echo '<div data-pra-paginate="Matches for recipient">';
                foreach($row['matches'] as $m){
                    $attempt=$recent[(string)$m['matchId']]??null;
                    echo '<p><a href="'.\h($m['url']).'">'.\h($m['name']).'</a><br>'.\h($m['localTime']).'<br><small>'.\h($m['reason']).'</small>';
                    if($attempt)echo '<br><strong>Recently attempted — suppressed for 24 hours</strong><br><small>'.\h(($attempt['state']??'')==='accepted'?'SMTP accepted':'Attempt reserved / delivery not confirmed').' · '.\h(self::time((int)$attempt['attempted'])).'</small>';
                    echo '</p>';
                }
                echo '</div>';
                if(self::previewable($row)&&$run['status']!=='cancelled'&&(!($critical&&$eligible&&$run['status']==='previewed'&&$live)||$remaining>0)){
                    $args=['pra_admin'=>'1','plan_run'=>$selected,'plan_preview'=>$row['id']];
                    echo '<p><a target="_blank" rel="noopener" href="'.\h(\url($args+['format'=>'html'])).'">HTML email preview</a> · <a target="_blank" rel="noopener" href="'.\h(\url($args+['format'=>'text'])).'">Plain-text preview</a></p>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        \adminPager($listing,$page,$label,$anchor,['plan_run'=>$selected]);
    }
    /** Redacted aggregate status, not proof of inbox delivery. */
    public static function deliverySummary(SenderStore $sender,int $now,?string $kind=null):void
    {
        $counts=$sender->counts($now,null,$kind);$worker=$sender->workerStatus();
        echo '<section><h3>'.($kind==='digest'?'Digest delivery':'Recruitment delivery monitor').'</h3><div class="stats">';
        foreach(['queued'=>'Queued','sending'=>'Sending','accepted'=>'SMTP accepted','not_confirmed'=>'Not confirmed','cancelled'=>'Cancelled','expired'=>'Expired'] as $key=>$label)echo '<div><strong>'.\h($counts[$key]).'</strong>'.\h($label).'</div>';
        echo '<div><strong>'.\h($sender->awaiting($now,null,$kind)).'</strong>Awaiting admission</div></div><p class="muted">Delivery ledger (90-day retention). Last worker probe: '.\h($worker['last_probe']?self::time((int)$worker['last_probe']):'Never').' · '.\h(str_replace('_',' ',$worker['probe_status'])).'. Last processing result: '.\h($worker['last_worker']?self::time((int)$worker['last_worker']):'Never').' · '.\h(str_replace('_',' ',$worker['worker_status'])).'. Last SMTP attempt: '.\h($worker['last_attempt']?self::time((int)$worker['last_attempt']):'Never').'.</p><p class="muted">Verification takes priority, then critical alerts and digests; shared capacity and runtime budget can defer work. See Capacity &amp; Performance for the current limits. SMTP accepted is not proof of inbox delivery. Unconfirmed attempts are never retried.</p></section>';
    }
    /** Protected, read-only aggregate data. No Green or Chess.com reads. */
    public static function capacitySnapshot(Registry $registry,string $root,int $now):?array
    {
        $cfg=VerificationTransport::config($root);
        if(!$cfg)return null;
        try{
            require_once __DIR__.'/DeliveryLane.php';
            $capacity=$registry->capacity($root);$p=$capacity->profile($cfg,$now);$lane=DeliveryLane::status($root,$now);
            return ['profile'=>$p,'stats'=>$capacity->performance($now,$p['limit']),'lane'=>$lane,'fast'=>$p['fast']&&$lane['active']];
        }finally{sodium_memzero($cfg['password']);}
    }
    private static function minutes(?int $seconds):string
    {
        if($seconds===null)return 'Beyond the assessed window';
        $m=(int)ceil($seconds/60);return $m>=60?intdiv($m,60).' h '.($m%60).' min':$m.' min';
    }
    private static function estimateNotice(Registry $registry,SenderStore $sender,string $root,int $count,int $now,int $window,string $kind,?int $run=null):void
    {
        if(!$count)return;
        try{
            $cfg=self::capacitySnapshot($registry,$root,$now);
            if(!$cfg){echo '<p class="notice">Delivery capacity is unavailable; no reliable completion estimate.</p>';return;}
            $ahead=(int)($registry->verificationCounts()['queued']??0);
            $critical=$sender->counts($now,null,'critical');$ahead+=$critical['queued']+$critical['sending']+$sender->awaiting($now,null,'critical');
            if($kind==='digest'){$digest=$sender->counts($now,null,'digest');$ahead+=$digest['queued']+$digest['sending']+$sender->awaiting($now,null,'digest');}
            if($run!==null){$own=$sender->counts($now,$run,$kind);$ahead=max(0,$ahead-$own['queued']-$own['sending']-$sender->awaiting($now,$run,$kind));}
            $e=$registry->capacity($root)->estimate($now,$cfg['profile']['limit'],$cfg['fast'],$ahead,$count,$window);
            echo '<div class="pra-capacity-estimate"><strong>Campaign delivery estimate</strong><dl><dt>Recipients to process</dt><dd>'.\h($count).'</dd><dt>Known priority / queued work ahead</dt><dd>'.\h($ahead).'</dd><dt>Maximum theoretical capacity</dt><dd>'.\h($cfg['fast']?$cfg['profile']['limit']:min(12,$cfg['profile']['limit'])).'/h</dd><dt>Remaining authorization / delivery window</dt><dd>'.\h(self::minutes($window)).'</dd><dt>Optimistic completion time</dt><dd>'.\h(self::minutes($e['seconds'])).'</dd><dt>Recipients at risk of expiry</dt><dd>'.\h($e['at_risk']).'</dd></dl>';
            if($e['at_risk']>0)echo '<p class="notice"><strong>Expiry warning:</strong> even at the current theoretical ceiling, '.\h($e['at_risk']).' recipient(s) may expire before an attempt. Consider a smaller campaign.</p>';
            echo '<p class="muted">Estimate includes current rolling reservations and provider backoff. Planning/revalidation, match starts, actual SMTP duration, future higher-priority requests and hosting limits can reduce throughput; not a delivery guarantee.</p></div>';
        }catch(\Throwable){echo '<p class="notice">Capacity estimate unavailable.</p>';}
    }
    public static function renderCapacity(Registry $registry,string $root,string $csrf,string $adminCsrf):void
    {
        $now=time();echo '<section id="pra-capacity-panel"><h2>Capacity &amp; Performance</h2><p class="muted">Last updated '.\h(self::time($now)).' · <a href="'.\h(\adminUrl(['tab'=>'capacity','plan_run'=>null])).'">Refresh</a></p>';
        try{$snap=self::capacitySnapshot($registry,$root,$now);}catch(\Throwable){$snap=null;}
        if(!$snap){echo '<p class="notice">Shared SMTP capacity unavailable; live attempts fail closed.</p></section>';return;}
        $p=$snap['profile'];$s=$snap['stats'];$lane=$snap['lane'];
        $sender=$registry->sender();$counts=$sender->counts($now);$v=$registry->verificationCounts();
        $waiting=$counts['queued']+$counts['sending']+$sender->awaiting($now)+(int)($v['queued']??0);
        $estimate=$registry->capacity($root)->estimate($now,$p['limit'],$snap['fast'],0,$waiting,86400);
        echo '<div class="stats pra-capacity-stats">';
        foreach(['Messages accepted by SMTP — last 60 min'=>$s['accepted_total'],'Effective rolling-hour capacity'=>$p['limit'].'/h','Reservations — last 60 min'=>$s['total'].' / '.$s['limit'],'Remaining reservations'=>$s['remaining']] as $label=>$value)echo '<div><strong>'.\h($value).'</strong>'.\h($label).'</div>';
        echo '</div><meter class="pra-capacity-meter" min="0" max="'.\h($s['limit']).'" value="'.\h(min($s['total'],$s['limit'])).'" aria-label="Rolling-hour SMTP reservations"></meter><p class="muted">Rolling 60 minutes, not a calendar hour. All reservations consume quota, including failed, unresolved and interrupted work. SMTP accepted is not proof of inbox delivery; other mailbox traffic is not measured.</p>';
        echo '<h3>Transmission activity — last 60 minutes</h3><dl>';
        foreach(['verification'=>'Verification emails accepted','critical'=>'Critical alerts accepted','digest'=>'Digests accepted','unknown'=>'Accepted, type unavailable'] as $k=>$label)echo '<dt>'.\h($label).'</dt><dd>'.\h($s['accepted'][$k]).'</dd>';
        echo '<dt>Other reservations (failed, unresolved or in progress)</dt><dd>'.\h($s['other']).'</dd><dt>Earlier-release reservations, outcome unavailable</dt><dd>'.\h($s['legacy_unknown']).'</dd></dl>';
        echo '<h3>Hourly activity — last 24 UTC clock-hour buckets</h3><p class="muted">Gold: SMTP accepted reservations · Grey: other reservations. Current hour is partial.</p>';
        $max=max(1,...array_column($s['hours'],'total'));$w=720;$h=158;$base=118;
        echo '<svg class="pra-capacity-chart" viewBox="0 0 720 158" role="img" aria-label="Hourly SMTP reservations and accepted messages">';
        foreach($s['hours'] as $i=>$r){
            $x=8+$i*29;$all=round(100*$r['total']/$max,2);$ok=round(100*$r['accepted']/$max,2);
            echo '<g><title>'.\h(gmdate('H:i',$r['at']).' UTC: '.$r['accepted'].' accepted / '.$r['total'].' reservations').'</title><rect class="pra-chart-other" x="'.$x.'" y="'.($base-$all).'" width="20" height="'.$all.'"/><rect class="pra-chart-accepted" x="'.$x.'" y="'.($base-$ok).'" width="20" height="'.$ok.'"/>';
            if($i%4===0||$i===23)echo '<text x="'.$x.'" y="138" font-size="12">'.\h(gmdate('H',$r['at'])).'</text>';echo '</g>';
        }
        echo '</svg><details><summary>Hourly figures</summary><div class="scroll"><table><thead><tr><th>UTC hour</th><th>Reservations</th><th>Accepted</th></tr></thead><tbody>';
        foreach(array_reverse($s['hours']) as $r)echo '<tr><td>'.\h(self::time($r['at'])).'</td><td>'.\h($r['total']).'</td><td>'.\h($r['accepted']).'</td></tr>';
        echo '</tbody></table></div></details><h3>Automatic capacity progression</h3><dl><dt>Policy</dt><dd>'.($p['configured']?'IONOS Email Basic / Pro — confirmed':'Conservative G2 fallback — mailbox unconfirmed').'</dd><dt>Mailbox creation date (UTC)</dt><dd>'.\h($p['creation_day']?:'Not confirmed').'</dd><dt>Conservative completed age</dt><dd>'.($p['configured']?\h($p['age']).' days':'—').'</dd><dt>IONOS documented limit</dt><dd>'.($p['configured']?\h($p['provider']).'/h':'Not established').'</dd><dt>Delayed provider-safe capacity</dt><dd>'.($p['configured']?\h($p['safe']).'/h':'Not established').'</dd><dt>Administrator ceiling</dt><dd>'.\h($p['admin_ceiling']).'/h</dd><dt>Operational ceiling</dt><dd>'.\h($p['operational_ceiling']).'/h (theoretical, deadline-limited)</dd><dt>Provider quota safety margin</dt><dd>20%</dd><dt>Age security margin</dt><dd>48 hours after documented threshold; creation date treated as end of UTC day</dd><dt>Next provider increment</dt><dd>'.($p['configured']?($p['next_at']?\h(self::time($p['next_at']).' → '.$p['next_limit'].'/h'):'Maximum reached'):'Confirm mailbox first').'</dd><dt>Quota penalty steps</dt><dd>'.\h($p['penalty_steps']).' (one step recovers after 24 h and a successful SMTP acceptance)</dd><dt>Provider backoff</dt><dd>'.($s['paused_until']>$now?\h(self::time($s['paused_until'])):'Inactive').'</dd></dl>';
        echo '<p><a href="https://www.ionos.fr/assistance/email/sujets-generaux/quelles-sont-les-restrictions-concernant-lenvoi-de-mails-en-masse/" target="_blank" rel="noopener noreferrer">IONOS documented limits</a>. Automatic progression applies only to the confirmed mailbox identity. A changed identity requires reconfirmation; no credentials are shown.</p>';
        echo '<details id="pra-capacity-policy"><summary>Configure mailbox policy</summary><form method="post" action="'.\h(\adminUrl(['tab'=>'capacity'])).'">';\formToken($csrf,$adminCsrf);
        echo '<label>Mailbox creation date (UTC)<input type="date" name="mailbox_created" max="'.\h(gmdate('Y-m-d',$now)).'" value="'.\h($p['creation_day']).'" required></label><label>Administrator ceiling (1–400 reservations/hour)<input type="number" name="admin_ceiling" min="1" max="400" value="'.\h($p['admin_ceiling']).'" required></label><label class="choice"><input type="checkbox" name="confirm_ionos" value="1" required> I confirm this is an IONOS Email Basic or Email Pro mailbox dedicated to PRA, with the creation date entered above.</label><label class="choice"><input type="checkbox" name="confirm_policy" value="1" required> Enable automatic progression with the quota and age margins; actual sending remains subject to resource and consent checks.</label><button name="action" value="capacity_configure">Save and enable policy</button></form>';
        if($p['configured']){echo '<form method="post" action="'.\h(\adminUrl(['tab'=>'capacity'])).'">';\formToken($csrf,$adminCsrf);echo '<label class="choice"><input type="checkbox" name="confirm_policy" value="1" required> Restore conservative G2 pacing.</label><button class="secondary" name="action" value="capacity_disable">Disable automatic progression</button></form>';}
        echo '</details><h3>Worker performance</h3><dl><dt>Execution route</dt><dd>'.($lane['active']?'Dedicated one-minute worker':'Existing maintenance fallback').'</dd><dt>Last dedicated heartbeat (UTC)</dt><dd>'.($lane['last']?\h(self::time($lane['last'])):'Never for this release').'</dd><dt>Last channel / result</dt><dd>'.\h(str_replace('_',' ',$lane['channel'].' / '.$lane['result'])).'</dd><dt>Effective automatic pacing</dt><dd>'.($snap['fast']?'Distributed minute slots, up to 7 sequential attempts per tick':'One combined automatic attempt per five minutes').'</dd><dt>Known eligible queue / awaiting admission</dt><dd>'.\h($waiting).'</dd><dt>Optimistic queue clearance</dt><dd>'.($waiting?\h(self::minutes($estimate['seconds'])):'No queued work').'</dd><dt>Average accepted reservation-to-response duration (last hour)</dt><dd>'.($s['avg_ms']===null?'No observations':\h(number_format($s['avg_ms']/1000,2)).' s').'</dd></dl><p class="muted">One SMTP connection at a time; each tick has a hard runtime budget. Actual throughput may be lower. Planning is still bounded and resumable on maintenance. Verification takes priority, followed by critical alerts and digests.</p>';
        self::renderPerformance($registry,$now);
        echo '<h3>Recent capacity changes</h3><table><thead><tr><th>UTC</th><th>Event</th><th>Capacity /h</th></tr></thead><tbody>';
        foreach($s['events'] as $e)echo '<tr><td>'.\h(self::time((int)$e['at'])).'</td><td>'.\h(str_replace('_',' ',$e['kind'])).'</td><td>'.($e['capacity']?\h($e['capacity']):'—').'</td></tr>';
        echo '</tbody></table><p class="muted">Refreshes every minute when visible, except while editing policy.</p><script defer src="/assets/js/pages/emailalerts-capacity.js?v=2.16.12-pra-g3"></script></section>';
    }
    private static function renderPerformance(Registry $registry,int $now):void
    {
        $period=(int)($_GET['perf_days']??7);if(!in_array($period,[1,7,30,90],true))$period=7;
        echo '<h3>Historical processing performance</h3><p class="muted">Active processing time, not waiting between cron invocations. Best-effort measurements begin with G3.1; up to 90 days / one million samples. SMTP timing includes final live eligibility checks.</p><p>';
        foreach([1,7,30,90] as $days)echo '<a href="'.\h(\adminUrl(['tab'=>'capacity','perf_days'=>$days])).'">'.($days===$period?'<strong>':'').\h($days.' day'.($days===1?'':'s')).($days===$period?'</strong>':'').'</a> · ';
        echo '</p>';
        try{$data=$registry->performance()->summary($now,$period);}catch(\Throwable){echo '<p>Historical timings unavailable.</p>';return;}
        echo '<div class="scroll"><table><thead><tr><th>Measurement</th><th>Samples</th><th>Latest</th><th>Average</th><th>Maximum</th><th>P95</th></tr></thead><tbody>';
        foreach(Performance::LABELS as $key=>$label){
            $r=$data['stats'][$key]??null;$format=static fn($v)=>$v===null?'—':number_format((float)$v/($key==='planning_rate'?1:1000),2).($key==='planning_rate'?'/s':' s');
            echo '<tr><td>'.\h($label).'</td><td>'.\h($r['n']??0).'</td>';
            foreach(['latest','avg','maximum','p95'] as $k)echo '<td>'.\h($format($r[$k]??null)).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div><p class="muted">P95 shown for 20–10,000 observations; unavailable values are not estimated.</p>';
        $groups=[];foreach($data['days'] as $row)$groups[$row['metric']][]=$row;
        foreach(['planning_run_ms'=>'Daily average planning time','generation_ms'=>'Daily average email generation','smtp_ms'=>'Daily average SMTP duration','latency_ms'=>'Daily average scheduled delivery latency','digest_accepted'=>'Daily digests accepted','critical_accepted'=>'Daily critical alerts accepted','verification_accepted'=>'Daily verification emails accepted'] as $metric=>$label){
            $rows=$groups[$metric]??[];if(!$rows)continue;$count=str_ends_with($metric,'_accepted');$values=array_map(static fn($r)=>(float)$r[$count?'n':'avg'],$rows);$max=max(1,...$values);$width=700;$step=$width/max(1,count($rows));$bar=max(1,min(32,$step-2));
            echo '<h4>'.\h($label).'</h4><svg class="pra-capacity-chart" viewBox="0 0 720 130" role="img" aria-label="'.\h($label).'">';
            foreach($rows as $i=>$row){$height=round(95*$values[$i]/$max,2);$x=8+$i*$step;echo '<rect class="pra-chart-accepted" x="'.\h($x).'" y="'.\h(100-$height).'" width="'.\h($bar).'" height="'.\h($height).'"><title>'.\h(gmdate('Y-m-d',(int)$row['day']).' · '.($count?(int)$values[$i]:number_format($values[$i]/1000,2).' s')).'</title></rect>';if($i===0||$i===count($rows)-1)echo '<text x="'.\h(min(655,$x)).'" y="120" font-size="12">'.\h(gmdate('m-d',(int)$row['day'])).'</text>';}
            echo '</svg>';
        }
    }
    private static function viewerTime(?int $when):string
    {
        if(!$when)return '—';
        return '<time data-pra-viewer-time datetime="'.\h(gmdate(DATE_ATOM,$when)).'">'.\h(gmdate('D, j M Y H:i',$when).' UTC').'</time>';
    }
    private static function digestSummary(Registry $registry,PlanningStore $ledger,SenderStore $sender):void
    {
        $now=time();$check=$ledger->digestCheck();
        echo '<h3>Schedule monitor</h3><dl><dt>Last due-period check / planning progress</dt><dd>'.\h($check['checked_at']?self::time((int)$check['checked_at']):'Never').'</dd><dt>Result</dt><dd>'.\h(str_replace('_',' ',$check['status'])).'</dd><dt>Subscribers checked for due periods</dt><dd>'.\h($check['scanned']).($check['complete']?'':' (bounded / incomplete)').'</dd><dt>Unconsumed due periods</dt><dd>'.\h($check['due']).($check['complete']?'':' (lower bound)').'</dd><dt>Earliest next schedule observed <span data-pra-viewer-zone>(UTC)</span></dt><dd>'.($check['next_due']?self::viewerTime((int)$check['next_due']):'Not established').'</dd></dl>';
        if($check['run_id'])try{
            $r=$ledger->run((int)$check['run_id']);$c=$ledger->counts((int)$r['id']);$d=$sender->counts($now,(int)$r['id'],'digest');
            echo '<p>Run <a href="'.\h(\adminUrl(['plan_run'=>$r['id']])).'">#'.\h($r['id']).'</a> · '.\h($r['checked']).' checked · '.\h($c['planned']??0).' eligible plans · '.\h($c['empty']??0).' empty periods · '.\h($r['deferred']).' deferred · '.\h($d['queued']).' queued · '.\h($d['accepted']).' SMTP accepted.</p>';
        }catch(\Throwable){}
        echo '<p class="muted">No new planning runs are needed when no actionable due periods remain. Deferred missing-rating or club-membership assessments can use a bounded local Green change probe; other retries are time-bounded. No additional Chess.com calls.</p>';
        $page=\adminPageNumber('digest_schedule_page');$list=$registry->list('',$page,10);$last=max(1,(int)ceil($list['total']/10));if($page>$last)$list=$registry->list('',$last,10);
        $assessments=$ledger->digestAssessments(array_column($list['rows'],'record_key'));
        echo '<details id="pra-digest-schedule" open><summary>Subscriber schedules</summary><div class="scroll"><table><thead><tr><th>Subscriber</th><th>Frequency / delivery scope</th><th>Next scheduled digest <span data-pra-viewer-zone>(UTC)</span></th><th>Last digest assessment</th></tr></thead><tbody>';
        foreach($list['rows'] as $row){
            $p=$row['preferences'];$due=$row['status']==='active'&&$row['configured']?Planner::nextUnconsumedDue($row,$now,$ledger):null;
            $local=self::viewerTime($due);
            $zone=$p['timezone']?:'UTC';$scheduleZone=$due===null?$zone:(new \DateTimeImmutable('@'.$due))->setTimezone(new \DateTimeZone($zone))->format('T');
            $scope=$sender->recipientAllowed('digest',$row['record_key'])&&$due!==null?'Live scope':'Not in live digest scope';
            $a=$assessments[$row['record_key']]??null;$assessment='—';
            if($a&&(int)$a['revision']===$row['revision']){
                $assessment=\h(ucfirst($a['outcome']).' · '.$a['reason']).'<br><small>'.\h(self::time((int)$a['assessed_at'])).($a['outcome']==='deferred'?' · Next retry '.self::viewerTime((int)$a['next_check']):'').'</small>';
            }elseif($row['status']==='paused')$assessment='Notifications paused';
            echo '<tr><td>'.\h($row['username']).'<br><small>'.\h(str_replace('_',' ',$row['status'])).'</small></td><td>'.\h(Planner::scheduleLabel($p)).($p['frequency']!=='critical'?' · '.\h($scheduleZone):'').'<br><small>'.\h($scope).'</small></td><td>'.$local.'</td><td>'.$assessment.'</td></tr>';
        }
        echo '</tbody></table></div>';\adminPager($list,'digest_schedule_page','Subscriber schedules','pra-digest-schedule');echo '</details>';
        self::deliverySummary($sender,$now,'digest');
    }
    public static function render(Registry $registry,string $csrf,string $adminCsrf,?int $selected,string $tab='digests',?string $webRoot=null):void
    {
        $webRoot=$webRoot??(string)(getenv('P2K_PUBLIC_ROOT')?:dirname(__DIR__,3));
        $ledger=$registry->planning();$sender=$registry->sender();$controls=$sender->controls();$critical=$tab==='critical';
        $run=null;
        if($selected)try{$run=$ledger->run($selected);}catch(\InvalidArgumentException){$selected=null;}
        echo '<section><h2>'.($critical?'Critical alerts':'Notification planning — Digests').'</h2><p class="notice">'.($controls[$critical?'critical':'digest']['enabled']?\h(SenderStore::modeLabel($controls[$critical?'critical':'digest'])):'Live delivery paused. Preview and held staging only.').' <a href="'.\h(\adminUrl(['tab'=>'settings','plan_run'=>null,'campaign_select'=>null])).'">Delivery settings</a></p>';
        if(!$critical){
            echo '<dl><dt>Automatic digest planning</dt><dd>'.($ledger->automatic()?'Enabled':'Paused').'</dd><dt>Schedule</dt><dd>Daily 08:00 / weekly Monday 08:00 / custom weekdays and hour, subscriber time zone (UTC fallback)</dd><dt>Recruitment window</dt><dd>Next 5–10 days per subscriber (default 7)</dd><dt>Matches per digest</dt><dd>Up to 5–10 per subscriber (default 10)</dd></dl>';
            self::action('plan_automatic',$ledger->automatic()?'Pause automatic planning':'Enable automatic planning',$csrf,$adminCsrf,['enabled'=>$ledger->automatic()?'0':'1']);
            echo '<div class="pra-plan-actions">';
            self::action('plan_start','Preview digests now',$csrf,$adminCsrf,['kind'=>'digest_preview']);
            self::action('plan_start','Run due digest planning',$csrf,$adminCsrf,['kind'=>'digest']);
            echo '</div><p class="muted">Preview ignores schedule timing but honors every eligibility and preference filter. Due planning observes local schedule slots and deduplicates them. Relevant matches remain in digests regardless of earlier emails. A completed empty period creates no digest.</p>';
            self::digestSummary($registry,$ledger,$sender);
        }else{
            echo '<p class="muted">You decide which matches need a critical call. Only players with current consent, membership, matching preferences and rating, and unlocked, unjoined registration qualify. Automatic digests retain the personalized recommendation model.</p>';
            $edit=($_GET['campaign_select']??'')==='1';
            $editable=$run&&in_array($run['status'],['building','previewed'],true);
            if(!$selected||($edit&&$editable)){self::picker($registry,$csrf,$adminCsrf,$edit&&$editable?$run:null);$selected=null;}
            else{
                echo '<div class="pra-plan-actions">';
                if($editable)echo '<a class="button secondary" href="'.\h(\adminUrl(['campaign_select'=>'1'])).'">Edit preview</a>';
                echo '<a class="button secondary" href="'.\h(\adminUrl(['plan_run'=>null,'campaign_select'=>null])).'">New critical alert</a></div>';
            }
        }
        if($selected){
            try{$run=$ledger->run($selected);}catch(\InvalidArgumentException){echo '<p>Planning run unavailable.</p></section>';return;}
            $counts=$ledger->counts($selected);
            echo '<h3 id="pra-run-details">'.($critical?'2. Review audience':'Run details').' — #'.\h($selected).'</h3><p><strong>'.\h(self::status($run['status']).($run['status']==='completed'&&(int)$run['deferred']>0?' — deferred assessments remain':'')).'</strong> · Created by '.\h($run['actor']).' · '.\h(self::time((int)$run['created'])).'</p>';
            $dedupe=$critical&&$run['status']==='previewed'?$sender->criticalPreviewCounts($selected,time()):null;
            if($critical){
                echo '<div class="stats"><div><strong>'.\h(count($run['selection'])).'</strong>Selected matches</div><div><strong>'.\h(($counts['candidate']??0)+($counts['planned']??0)).'</strong>Eligible players</div><div><strong>'.\h($sender->eligibleCount($selected)).'</strong>Eligible live recipients</div>';
                if($dedupe!==null)echo '<div><strong>'.\h($dedupe['sendable']).'</strong>Recipients with new matches</div><div><strong>'.\h($dedupe['duplicate_only']).'</strong>All matches recently attempted</div><div><strong>'.\h($dedupe['suppressed']).'</strong>Recipient-match duplicates</div>';
                echo '</div>';
                if($dedupe&&$dedupe['suppressed'])echo '<p class="notice">Recently attempted critical calls are excluded from later critical alerts for 24 hours, including unconfirmed attempts. Digests do not suppress critical alerts. Counts reflect the current attempt ledger; final eligibility and duplicates are checked again before sending.</p>';
            }
            ob_start();
            if($run['selection']){
                $names=$ledger->campaignNames($selected);
                // Older PRA-C runs have no name snapshot. Resolve only missing IDs from Green.
                $missing=array_values(array_filter($run['selection'],static fn($id)=>!isset($names[$id])));
                if($missing)try{
                    $q=GreenConfig::core()->prepare('SELECT match_id,name FROM p2k_g_matches WHERE match_id IN ('.implode(',',array_fill(0,count($missing),'?')).')');$q->execute($missing);
                    foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $m)$names[(string)$m['match_id']]=$m['name'];
                }catch(\Throwable){}
                echo '<h4>Selected matches</h4><ul>';
                foreach($run['selection'] as $id)echo '<li><a href="https://www.chess.com/club/matches/'.\h($id).'">'.\h($names[$id]??('Match #'.$id)).'</a></li>';
                echo '</ul>';
            }
            if($run['message']!=='')echo '<p>Administrator message: '.\h($run['message']).'</p>';
            if($run['authorized_by']!==null)echo '<p>Planning approved by '.\h($run['authorized_by']).' · '.\h(self::time((int)$run['authorized_at'])).'</p>';
            echo '<div class="stats pra-simulation-stats">';
            foreach(['checked'=>'Subscribers checked','skipped'=>'Skipped / duplicate / not due','deferred'=>'Deferred / changed'] as $key=>$label)echo '<div><strong>'.\h($run[$key]).'</strong>'.\h($label).'</div>';
            foreach(['planned'=>'Verified plans','candidate'=>'Verified candidates','preview_pending'=>'Pending previews','preview_active'=>'Verified previews','empty'=>'Empty due periods','cancelled'=>'Cancelled plans'] as $key=>$label)echo '<div><strong>'.\h($counts[$key]??0).'</strong>'.\h($label).'</div>';
            echo '</div>';
            $summary=ob_get_clean();
            if(in_array($run['status'],['building','authorizing','reviewing'],true)){
                echo '<p role="status">Audience processing: '.\h($run['checked']).' subscribers checked. Continue if the bounded evaluation is not complete.</p>';
                self::action('plan_step','Continue audience evaluation',$csrf,$adminCsrf,['run_id'=>$selected]+($run['status']==='authorizing'&&!$sender->hasIntent($selected)?['stage_after_approval'=>'1']:[]),$selected);
            }
            $planPage=$ledger->adminPage($critical?'eligible_plans':'plans',\adminPageNumber('plans_page'),$selected);
            echo '<h4 id="pra-recipient-plans">'.($critical?'Eligible recipients':'Recipient plans and previews').'</h4>';
            self::recipientTable($planPage,$run,$selected,'plans_page','Recipient plans','pra-recipient-plans',$critical,$sender);
            echo '<div class="pra-plan-actions">';
            if($run['kind']==='critical'&&$run['status']==='previewed'){
                if($sender->canAuthorize($run,time())){
                    self::startForm($csrf,$adminCsrf,['run_id'=>$selected,'sender_epoch'=>(int)$controls['critical']['epoch']],$selected);
                    $liveCount=$dedupe['sendable'];
                    echo '<p><strong>'.\h($liveCount).' live recipient(s)</strong> · '.\h(SenderStore::modeLabel($controls['critical'])).'</p>';
                    self::estimateNotice($registry,$sender,$webRoot,$liveCount,time(),SenderStore::CRITICAL_VALIDITY,'critical');
                    echo '<label class="choice"><input type="checkbox" name="confirm_plan" value="1" required> I authorize the reviewed audience of '.\h($dedupe['eligible']).' eligible live recipients, of whom '.\h($liveCount).' currently have new matches. Eligibility and recent attempts will be checked again before transmission.</label><button name="action" value="plan_send">Send critical alert</button></form>';
                }else{
                    if($controls['critical']['enabled']){
                        if($dedupe&&$dedupe['eligible']>0&&$dedupe['sendable']===0)echo '<p class="notice">No live email is expected: all eligible live recipients have already had these matches attempted in the last 24 hours. Select new matches or return after the cooldown.</p>';
                        else echo '<p>No current live authorization is possible for this preview. Create a fresh preview with recipients in the enabled scope.</p>';
                    }
                    self::startForm($csrf,$adminCsrf,['run_id'=>$selected,'stage_after_approval'=>'1'],$selected);
                    echo '<label class="choice"><input type="checkbox" name="confirm_plan" value="1" required> Authorize this reviewed audience only. Pending members remain preview-only; no emails will be sent.</label><button name="action" value="plan_approve">Authorize &amp; stage (no sending)</button></form>';
                }
            }
            if($sender->hasIntent($selected)||($run['kind']==='digest'&&$run['status']==='completed'&&$controls['digest']['enabled'])){
                $now=time();$live=$sender->counts($now,$selected);$awaiting=$sender->awaiting($now,$selected);
                $state=$run['status']==='cancelled'?'Cancelled':($run['kind']==='critical'?($run['status']==='authorized'?$sender->admissionStatus($run,$now):'Awaiting completed audience revalidation'):'Scheduled live scope; only post-activation due plans can be admitted');
                echo '<p role="status"><strong>Live delivery:</strong> '.\h($state).' · <a href="'.\h(\adminUrl(['tab'=>$tab,'plan_run'=>$selected])).'">Refresh status</a></p>';
                if($sender->hasIntent($selected)){
                    $expiry=$sender->authorizationExpiry($selected);
                    echo '<p>Authorization expires: '.\h(self::time($expiry)).'</p>';
                    $left=$live['queued']+$live['sending']+$sender->awaiting($now,$selected,'critical');
                    if($expiry>$now)self::estimateNotice($registry,$sender,$webRoot,$left,$now,$expiry-$now,'critical',$selected);
                }
                if($sender->hasIntent($selected))echo '<p>Initially authorized: '.\h($sender->audienceCount($selected)).' · Not admitted: '.\h(max(0,$sender->audienceCount($selected)-array_sum($live))).' (includes eligibility removals and unadmitted plans).</p>';
                echo '<div class="stats"><div><strong>'.\h($awaiting).'</strong>Awaiting admission</div>';
                foreach(['queued'=>'Queued','sending'=>'Sending','accepted'=>'SMTP accepted','not_confirmed'=>'Not confirmed','cancelled'=>'Cancelled','expired'=>'Expired'] as $key=>$label)echo '<div><strong>'.\h($live[$key]).'</strong>'.\h($label).'</div>';
                echo '</div>';
            }elseif(in_array($run['status'],['completed','authorized'],true)){
                self::startForm($csrf,$adminCsrf,['run_id'=>$selected],$selected);
                echo '<label class="choice"><input type="checkbox" name="confirm_delivery" value="1" required> Confirm staging (up to 50 additional held entries; no sending)</label><button name="action" value="delivery_stage">Stage held recipients</button> <button class="secondary" name="action" value="delivery_cancel">Cancel held recipients</button></form>';
                self::action('plan_review','Revalidate existing plans',$csrf,$adminCsrf,['run_id'=>$selected],$selected);
            }
            if($run['status']!=='cancelled')self::action('plan_cancel','Cancel planning run',$csrf,$adminCsrf,['run_id'=>$selected],$selected);
            echo '</div><p class="muted">Revalidation can only remove matches or cancel plans, not enlarge the audience. Only explicitly authorized live delivery may transmit.</p>';
            echo '<details id="pra-campaign-summary"><summary>Selected matches, message and planning details</summary>'.$summary.'</details>';
            if($critical){
                $otherPage=$ledger->adminPage('other_plans',\adminPageNumber('other_plans_page'),$selected);
                echo '<details id="pra-other-plans"'.(isset($_GET['other_plans_page'])?' open':'').'><summary>Preview-only, cancelled or empty plans ('.\h($otherPage['total']).')</summary>';
                self::recipientTable($otherPage,$run,$selected,'other_plans_page','Other recipient plans','pra-other-plans',true,$sender);
                echo '</details>';
            }
            if($run['kind']==='critical'){
                $diagnosticPage=$ledger->adminPage('diagnostics',\adminPageNumber('diagnostics_page'),$selected);$diagnostics=$diagnosticPage['rows'];
                echo '<details id="pra-audience-exclusions"'.(isset($_GET['diagnostics_page'])?' open':'').'><summary>Audience exclusions and unresolved matches</summary><p class="muted">Recorded during audience construction; not a new eligibility assessment. Partial exclusions do not invalidate qualifying matches. Subscription changes may make these historical results obsolete.</p>';
                if(!$diagnostics)echo '<p>No recorded exclusions on this page. Earlier PRA-C runs did not record individual exclusions.</p>';
                else{
                    echo '<div class="scroll"><table><thead><tr><th>Username</th><th>Result</th><th>Match-level reasons</th></tr></thead><tbody>';
                    foreach($diagnostics as $d){
                        echo '<tr><td>'.\h($d['username']).'</td><td>'.\h($d['reason']).((int)$d['current_revision']!==(int)$d['revision']?'<br><small>Subscription changed since evaluation</small>':'').'</td><td>';
                        foreach($d['details'] as $m)echo '<p><strong>'.\h($names[$m['matchId']]??$m['name']).'</strong><br>'.\h(implode('; ',$m['reasons'])).'</p>';
                        echo '</td></tr>';
                    }
                    echo '</tbody></table></div>';
                }
                \adminPager($diagnosticPage,'diagnostics_page','Audience exclusions','pra-audience-exclusions',['plan_run'=>$selected]);echo '</details>';
            }
            $eventPage=$ledger->adminPage('events',\adminPageNumber('events_page'),$selected);
            echo '<details id="pra-planning-history"'.(isset($_GET['events_page'])?' open':'').'><summary>Planning history</summary>';
            foreach($eventPage['rows'] as $e)echo '<p>'.\h(self::time((int)$e['at'])).' · '.\h($e['actor']).' · '.\h(str_replace('_',' ',$e['kind'])).'</p>';
            \adminPager($eventPage,'events_page','Planning history','pra-planning-history',['plan_run'=>$selected]);
            echo '</details>';
        }
        $showAll=($_GET['all_runs']??'')==='1';
        if(!$critical)echo '<p><a href="'.\h(\adminUrl(['all_runs'=>$showAll?null:'1','runs_page'=>null])).'">'.($showAll?'Hide routine empty runs':'Show all planning runs, including routine empty checks').'</a></p>';
        $runPage=$ledger->adminPage($critical?'critical_runs':($showAll?'digest_runs':'digest_runs_actionable'),\adminPageNumber('runs_page'));
        echo '<details id="pra-planning-runs"'.(isset($_GET['runs_page'])||!$critical?' open':'').'><summary>Recent planning runs</summary><div class="scroll"><table><thead><tr><th>Run</th><th>State</th><th>Checked</th><th>Updated (UTC)</th></tr></thead><tbody>';
        foreach($runPage['rows'] as $historyRun){
            echo '<tr><td><a href="'.\h(\adminUrl(['plan_run'=>$historyRun['id'],'campaign_select'=>null,'plans_page'=>null,'other_plans_page'=>null,'diagnostics_page'=>null,'events_page'=>null],'pra-run-details')).'">#'.\h($historyRun['id']).' · '.\h(self::kind($historyRun['kind'])).'</a></td><td>'.\h(self::status($historyRun['status']).($historyRun['status']==='completed'&&(int)$historyRun['deferred']>0?' — deferred assessments remain':'')).'</td><td>'.\h($historyRun['checked']).'</td><td>'.\h(self::time((int)$historyRun['updated'])).'</td></tr>';
        }
        echo '</tbody></table></div>';
        \adminPager($runPage,'runs_page','Recent planning runs','pra-planning-runs',$selected?['plan_run'=>$selected]:[]);echo '</details></section>';
    }
}
