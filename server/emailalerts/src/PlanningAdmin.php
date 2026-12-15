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
        $ids=array_values(array_unique(array_filter(array_map(static fn($m)=>(int)($m['matchId']??0),$matches))));
        $out=[];
        try{
            $green=GreenConfig::core();
            $repo=new \P2K\TeamPoints\Repository(\P2K\TeamPoints\PublicReadDatabase::core());
            foreach(array_chunk($ids,25) as $chunk){
                $q=$green->prepare('SELECT match_id,opponent_url FROM p2k_g_matches WHERE match_id IN ('.implode(',',array_fill(0,count($chunk),'?')).')');$q->execute($chunk);
                $slugs=[];
                foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $m){$slug=\P2K\TeamPoints\Repository::chessClubSlugFromUrl((string)$m['opponent_url']);if($slug!=='')$slugs[(string)$m['match_id']]=$slug;}
                $profiles=$repo->opponentProfileSnapshots(Registry::CLUB,array_values($slugs));
                foreach($slugs as $id=>$slug)$out[$id]=MessageRenderer::logo((string)($profiles[$slug]['icon_url']??''));
            }
        }catch(\Throwable){} // Cache absence must not prevent rendering the message.
        return $out;
    }
    public static function preview(Registry $registry,int $runId,int $planId,string $format):never
    {
        require_once __DIR__.'/MessageRenderer.php';
        $ledger=$registry->planning();
        try{$run=$ledger->run($runId);$row=$ledger->plan($runId,$planId);}catch(\InvalidArgumentException){\notice('Message preview unavailable.',404);}
        if(!$row||$run['status']==='cancelled'||!self::previewable($row))\notice('Message preview unavailable.',404);
        $subscriber=$registry->own($row['record_key']);
        if(!$subscriber||!$subscriber['email_set']||!$subscriber['consent_version']||!in_array($subscriber['status'],['active','pending_verification'],true)||$subscriber['revision']!==(int)$row['revision'])\notice('Subscription changed. Create a fresh planning preview.',409);
        $kind=$run['kind']==='critical'?'critical':$subscriber['preferences']['frequency'];
        if(!in_array($format,['html','text'],true)||!in_array($kind,['critical','daily','weekly'],true))\notice('Message preview unavailable.',400);
        $message=MessageRenderer::render($kind,$subscriber['username'],$row['matches'],$run['message'],$format==='html'?self::logos($row['matches']):[]);
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' https://images.chesscomfiles.com https://images.chess.com; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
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
    private static function recipientTable(array $listing,array $run,int $selected,string $page,string $label,string $anchor,bool $critical):void
    {
        if(!$listing['rows'])echo '<p>No eligible recipients in this view.</p>';
        else{
            echo '<div class="scroll"><table><thead><tr><th>Username</th><th>State</th><th>Matches and reasons</th></tr></thead><tbody>';
            foreach($listing['rows'] as $row){
                $eligible=in_array($row['status'],['candidate','planned'],true);
                $labelText=$critical&&$eligible?($row['record_key']===SenderStore::PILOT?'Eligible pilot recipient':'Eligible — outside live pilot'):self::status($row['status']);
                echo '<tr><td>'.\h($row['username']).'</td><td>'.\h($labelText).($eligible||$row['reason']===$labelText?'':'<br><small>'.\h($row['reason']).'</small>').'</td><td>';
                echo '<div data-pra-paginate="Matches for recipient">';
                foreach($row['matches'] as $m)echo '<p><a href="'.\h($m['url']).'">'.\h($m['name']).'</a><br>'.\h($m['localTime']).'<br><small>'.\h($m['reason']).'</small></p>';
                echo '</div>';
                if(self::previewable($row)&&$run['status']!=='cancelled'){
                    $args=['pra_admin'=>'1','plan_run'=>$selected,'plan_preview'=>$row['id']];
                    echo '<p><a target="_blank" rel="noopener" href="'.\h(\url($args+['format'=>'html'])).'">HTML email preview</a> · <a target="_blank" rel="noopener" href="'.\h(\url($args+['format'=>'text'])).'">Plain-text preview</a></p>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        \adminPager($listing,$page,$label,$anchor,['plan_run'=>$selected]);
    }
    public static function render(Registry $registry,string $csrf,string $adminCsrf,?int $selected,string $tab='digests'):void
    {
        $ledger=$registry->planning();$sender=$registry->sender();$controls=$sender->controls();$critical=$tab==='critical';
        $run=null;
        if($selected)try{$run=$ledger->run($selected);}catch(\InvalidArgumentException){$selected=null;}
        echo '<section><h2>'.($critical?'Critical alerts':'Notification planning — Digests').'</h2><p class="notice">'.($controls[$critical?'critical':'digest']['enabled']?'Live delivery enabled for ximoon only.':'Live delivery paused. Preview and held staging only.').' <a href="'.\h(\adminUrl(['tab'=>'settings','plan_run'=>null,'campaign_select'=>null])).'">Delivery settings</a></p>';
        if(!$critical){
            echo '<dl><dt>Automatic digest planning</dt><dd>'.($ledger->automatic()?'Enabled':'Paused').'</dd><dt>Schedule</dt><dd>Daily 08:00 / weekly Monday 08:00, subscriber local time (UTC fallback)</dd><dt>Recruitment window</dt><dd>Next seven days</dd></dl>';
            self::action('plan_automatic',$ledger->automatic()?'Pause automatic planning':'Enable automatic planning',$csrf,$adminCsrf,['enabled'=>$ledger->automatic()?'0':'1']);
            echo '<div class="pra-plan-actions">';
            self::action('plan_start','Preview digests now',$csrf,$adminCsrf,['kind'=>'digest_preview']);
            self::action('plan_start','Run due digest planning',$csrf,$adminCsrf,['kind'=>'digest']);
            echo '</div><p class="muted">Preview ignores schedule timing but honors every eligibility and preference filter. Due planning observes local schedule slots and deduplicates them. A completed empty period creates no digest.</p>';
        }else{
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
            echo '<h3 id="pra-run-details">'.($critical?'2. Review audience':'Run details').' — #'.\h($selected).'</h3><p><strong>'.\h(self::status($run['status'])).'</strong> · Created by '.\h($run['actor']).' · '.\h(self::time((int)$run['created'])).'</p>';
            if($critical)echo '<div class="stats"><div><strong>'.\h(count($run['selection'])).'</strong>Selected matches</div><div><strong>'.\h(($counts['candidate']??0)+($counts['planned']??0)).'</strong>Eligible players</div><div><strong>'.\h($sender->pilotPlan($selected)?1:0).'</strong>Eligible pilot recipients</div></div>';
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
            self::recipientTable($planPage,$run,$selected,'plans_page','Recipient plans','pra-recipient-plans',$critical);
            echo '<div class="pra-plan-actions">';
            if($run['kind']==='critical'&&$run['status']==='previewed'){
                if($sender->canAuthorize($run,time())){
                    self::startForm($csrf,$adminCsrf,['run_id'=>$selected,'sender_epoch'=>(int)$controls['critical']['epoch']],$selected);
                    echo '<label class="choice"><input type="checkbox" name="confirm_plan" value="1" required> I authorize this campaign to the eligible ximoon pilot only. Eligibility will be checked again before transmission.</label><button name="action" value="plan_send">Send critical alert</button></form>';
                }else{
                    if($controls['critical']['enabled'])echo '<p>No current live pilot authorization is possible for this preview. A fresh preview with an eligible ximoon is required.</p>';
                    self::startForm($csrf,$adminCsrf,['run_id'=>$selected,'stage_after_approval'=>'1'],$selected);
                    echo '<label class="choice"><input type="checkbox" name="confirm_plan" value="1" required> Authorize this reviewed audience only. Pending members remain preview-only; no emails will be sent.</label><button name="action" value="plan_approve">Authorize &amp; stage (no sending)</button></form>';
                }
            }
            if($sender->hasIntent($selected)){
                $live=$sender->runState($selected);
                echo '<p role="status"><strong>Live pilot delivery:</strong> '.\h($live?str_replace('_',' ',$live['state']).' — '.$live['reason']:($run['status']==='cancelled'?'Cancelled':($run['status']==='authorized'?$sender->admissionStatus($run,time()):'Awaiting completed audience revalidation'))).' · <a href="'.\h(\adminUrl(['tab'=>$tab,'plan_run'=>$selected])).'">Refresh status</a></p>';
            }elseif(in_array($run['status'],['completed','authorized'],true)){
                self::startForm($csrf,$adminCsrf,['run_id'=>$selected],$selected);
                echo '<label class="choice"><input type="checkbox" name="confirm_delivery" value="1" required> Confirm staging (up to 50 additional held entries; no sending)</label><button name="action" value="delivery_stage">Stage held recipients</button> <button class="secondary" name="action" value="delivery_cancel">Cancel held recipients</button></form>';
                self::action('plan_review','Revalidate existing plans',$csrf,$adminCsrf,['run_id'=>$selected],$selected);
            }
            if($run['status']!=='cancelled')self::action('plan_cancel','Cancel planning run',$csrf,$adminCsrf,['run_id'=>$selected],$selected);
            echo '</div><p class="muted">Revalidation can only remove matches or cancel plans, not enlarge the audience. Only explicitly authorized pilot delivery may transmit.</p>';
            echo '<details id="pra-campaign-summary"><summary>Selected matches, message and planning details</summary>'.$summary.'</details>';
            if($critical){
                $otherPage=$ledger->adminPage('other_plans',\adminPageNumber('other_plans_page'),$selected);
                echo '<details id="pra-other-plans"'.(isset($_GET['other_plans_page'])?' open':'').'><summary>Preview-only, cancelled or empty plans ('.\h($otherPage['total']).')</summary>';
                self::recipientTable($otherPage,$run,$selected,'other_plans_page','Other recipient plans','pra-other-plans',true);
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
        $runPage=$ledger->adminPage($critical?'critical_runs':'digest_runs',\adminPageNumber('runs_page'));
        echo '<details id="pra-planning-runs"'.(isset($_GET['runs_page'])||!$critical?' open':'').'><summary>Recent planning runs</summary><div class="scroll"><table><thead><tr><th>Run</th><th>State</th><th>Checked</th><th>Updated (UTC)</th></tr></thead><tbody>';
        foreach($runPage['rows'] as $historyRun){
            echo '<tr><td><a href="'.\h(\adminUrl(['plan_run'=>$historyRun['id'],'campaign_select'=>null,'plans_page'=>null,'other_plans_page'=>null,'diagnostics_page'=>null,'events_page'=>null],'pra-run-details')).'">#'.\h($historyRun['id']).' · '.\h(self::kind($historyRun['kind'])).'</a></td><td>'.\h(self::status($historyRun['status'])).'</td><td>'.\h($historyRun['checked']).'</td><td>'.\h(self::time((int)$historyRun['updated'])).'</td></tr>';
        }
        echo '</tbody></table></div>';
        \adminPager($runPage,'runs_page','Recent planning runs','pra-planning-runs',$selected?['plan_run'=>$selected]:[]);echo '</details></section>';
    }
}
