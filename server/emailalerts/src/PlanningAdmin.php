<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;
use P2K\Green\GreenConfig;

/** Existing OAuth/admin/CSRF gate in the page is the only entry point. */
final class PlanningAdmin
{
    private static function startForm(string $csrf,string $adminCsrf,array $hidden=[],?int $id=null):void
    {
        echo '<form method="post" action="'.\h(\url(['pra_admin'=>'1']+($id?['plan_run'=>$id]:[]))).'">';
        \formToken($csrf,$adminCsrf);
        foreach($hidden as $key=>$value)echo '<input type="hidden" name="'.\h($key).'" value="'.\h($value).'">';
    }
    private static function action(string $action,string $label,string $csrf,string $adminCsrf,array $hidden=[],?int $id=null):void
    {
        self::startForm($csrf,$adminCsrf,$hidden,$id);
        echo '<button name="action" value="'.\h($action).'">'.\h($label).'</button></form>';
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
    public static function render(Registry $registry,string $csrf,string $adminCsrf,?int $selected):void
    {
        $ledger=$registry->planning();
        echo '<section><h2>Notification planning</h2><p class="notice">PRA-E1 recruitment planning and message previews only. Recruitment delivery remains disabled. Pending subscribers are preview-only.</p><dl><dt>Automatic digest planning</dt><dd>'.($ledger->automatic()?'Enabled':'Paused').'</dd><dt>Schedule</dt><dd>Daily 08:00 / weekly Monday 08:00, subscriber local time (UTC fallback)</dd><dt>Recruitment window</dt><dd>Next seven days</dd><dt>Critical campaigns</dt><dd>Manual selection, preview, approval and revalidation only</dd></dl>';
        self::action('plan_automatic',$ledger->automatic()?'Pause automatic planning':'Enable automatic planning',$csrf,$adminCsrf,['enabled'=>$ledger->automatic()?'0':'1']);
        echo '<div class="pra-plan-actions">';
        self::action('plan_start','Preview digests now',$csrf,$adminCsrf,['kind'=>'digest_preview']);
        self::action('plan_start','Run due digest planning',$csrf,$adminCsrf,['kind'=>'digest']);
        echo '</div><p class="muted">Preview ignores schedule timing but honors every eligibility and preference filter. Due planning observes local schedule slots and deduplicates them. A completed empty period creates no digest.</p>';
        echo '<p><a href="'.\h(\adminUrl(['campaign_select'=>'1'],'pra-campaign-selection')).'">Select matches for a critical campaign</a></p>';
        if(($_GET['campaign_select']??'')==='1'){
            try{
                $planner=new Planner($registry,GreenConfig::core());$catalog=$planner->catalogue(time());
                echo '<h3 id="pra-campaign-selection">New critical campaign</h3><p>Choose up to ten matches starting within seven days. Only members opting into critical calls and competitively relevant to the selected matches can qualify.</p>';
                self::startForm($csrf,$adminCsrf,['kind'=>'critical']);
                echo '<div class="scroll"><table><thead><tr><th>Match</th><th>Start (UTC)</th><th>Category</th></tr></thead><tbody data-pra-paginate="Critical campaign matches">';
                foreach($catalog['matches'] as $m)echo '<tr><td><label class="choice"><input type="checkbox" name="matches[]" value="'.\h($m['matchId']).'"> '.\h($m['name']).'</label></td><td>'.\h(self::time((int)$m['startTime'])).'</td><td>'.\h($m['category']).'</td></tr>';
                echo '</tbody></table></div><label>Optional administrator message (plain text, maximum 1000 bytes)<textarea name="campaign_message" rows="3" maxlength="1000"></textarea></label><button name="action" value="plan_start">Build critical audience preview</button></form>';
            }catch(\Throwable){echo '<p>Green match catalogue unavailable. No campaign was created.</p>';}
        }
        $runPage=$ledger->adminPage('runs',\adminPageNumber('runs_page'));
        echo '<h3 id="pra-planning-runs">Recent planning runs</h3><div class="scroll"><table><thead><tr><th>Run</th><th>State</th><th>Checked</th><th>Updated (UTC)</th></tr></thead><tbody>';
        foreach($runPage['rows'] as $run){
            echo '<tr><td><a href="'.\h(\adminUrl(['plan_run'=>$run['id'],'plans_page'=>null,'diagnostics_page'=>null,'events_page'=>null],'pra-run-details')).'">#'.\h($run['id']).' · '.\h(self::kind($run['kind'])).'</a></td><td>'.\h(self::status($run['status'])).'</td><td>'.\h($run['checked']).'</td><td>'.\h(self::time((int)$run['updated'])).'</td></tr>';
        }
        echo '</tbody></table></div>';
        \adminPager($runPage,'runs_page','Recent planning runs','pra-planning-runs',$selected?['plan_run'=>$selected]:[]);
        if($selected){
            try{$run=$ledger->run($selected);}catch(\InvalidArgumentException){echo '<p>Planning run unavailable.</p></section>';return;}
            $counts=$ledger->counts($selected);
            echo '<h3 id="pra-run-details">Run #'.\h($selected).' · '.\h(self::kind($run['kind'])).'</h3><p><strong>'.\h(self::status($run['status'])).'</strong> · Created by '.\h($run['actor']).' · '.\h(self::time((int)$run['created'])).'</p>';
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
            echo '</div><div class="pra-plan-actions">';
            if(in_array($run['status'],['building','authorizing','reviewing'],true))self::action('plan_step','Continue bounded planning',$csrf,$adminCsrf,['run_id'=>$selected],$selected);
            if($run['kind']==='critical'&&$run['status']==='previewed'){
                self::startForm($csrf,$adminCsrf,['run_id'=>$selected],$selected);
                echo '<label class="choice"><input type="checkbox" name="confirm_plan" value="1" required> Authorize planning for this reviewed audience only. Pending members remain preview-only; no emails will be sent.</label><button name="action" value="plan_approve">Authorize critical planning</button></form>';
            }
            if(in_array($run['status'],['completed','authorized'],true))self::action('plan_review','Revalidate existing plans',$csrf,$adminCsrf,['run_id'=>$selected],$selected);
            if($run['status']!=='cancelled')self::action('plan_cancel','Cancel planning run',$csrf,$adminCsrf,['run_id'=>$selected],$selected);
            echo '</div><p class="muted">Approval does not create an email or activate a subscriber. Revalidation can only remove matches or cancel plans, not enlarge the audience.</p>';
            $planPage=$ledger->adminPage('plans',\adminPageNumber('plans_page'),$selected);$rows=$planPage['rows'];
            echo '<h4 id="pra-recipient-plans">Recipient plans and previews</h4><div class="scroll"><table><thead><tr><th>Username</th><th>State</th><th>Due / preview time</th><th>Matches and reasons</th></tr></thead><tbody>';
            foreach($rows as $row){
                echo '<tr><td>'.\h($row['username']).'</td><td>'.\h(self::status($row['status'])).($row['reason']===self::status($row['status'])?'':'<br><small>'.\h($row['reason']).'</small>').'</td><td>'.\h(self::time((int)$row['due'])).'<br>'.\h($row['slot']??'').'</td><td>';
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
            \adminPager($planPage,'plans_page','Recipient plans','pra-recipient-plans',['plan_run'=>$selected]);
            if($run['kind']==='critical'){
                $diagnosticPage=$ledger->adminPage('diagnostics',\adminPageNumber('diagnostics_page'),$selected);$diagnostics=$diagnosticPage['rows'];
                echo '<h4 id="pra-audience-exclusions">Audience exclusions and unresolved matches</h4><p class="muted">Recorded during audience construction; not a new eligibility assessment. Partial exclusions do not invalidate qualifying matches. Subscription changes may make these historical results obsolete.</p>';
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
                \adminPager($diagnosticPage,'diagnostics_page','Audience exclusions','pra-audience-exclusions',['plan_run'=>$selected]);
            }
            $eventPage=$ledger->adminPage('events',\adminPageNumber('events_page'),$selected);
            echo '<details id="pra-planning-history"'.(isset($_GET['events_page'])?' open':'').'><summary>Planning history</summary>';
            foreach($eventPage['rows'] as $e)echo '<p>'.\h(self::time((int)$e['at'])).' · '.\h($e['actor']).' · '.\h(str_replace('_',' ',$e['kind'])).'</p>';
            \adminPager($eventPage,'events_page','Planning history','pra-planning-history',['plan_run'=>$selected]);
            echo '</details>';
        }
        echo '</section>';
    }
}
