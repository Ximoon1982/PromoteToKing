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
    public static function render(Registry $registry,string $csrf,string $adminCsrf,?int $selected):void
    {
        $ledger=$registry->planning();
        echo '<section><h2>Notification planning</h2><p class="notice">PRA-C planning only. No emails, verification links or SMTP jobs can be generated or sent. Pending subscribers are preview-only.</p><dl><dt>Automatic digest planning</dt><dd>'.($ledger->automatic()?'Enabled':'Paused').'</dd><dt>Schedule</dt><dd>Daily 08:00 / weekly Monday 08:00, subscriber local time (UTC fallback)</dd><dt>Recruitment window</dt><dd>Next seven days</dd><dt>Critical campaigns</dt><dd>Manual selection, preview, approval and revalidation only</dd></dl>';
        self::action('plan_automatic',$ledger->automatic()?'Pause automatic planning':'Enable automatic planning',$csrf,$adminCsrf,['enabled'=>$ledger->automatic()?'0':'1']);
        echo '<div class="pra-plan-actions">';
        self::action('plan_start','Preview digests now',$csrf,$adminCsrf,['kind'=>'digest_preview']);
        self::action('plan_start','Run due digest planning',$csrf,$adminCsrf,['kind'=>'digest']);
        echo '</div><p class="muted">Preview ignores schedule timing but honors every eligibility and preference filter. Due planning observes local schedule slots and deduplicates them. A completed empty period creates no digest.</p>';
        echo '<p><a href="'.\h(\url(['pra_admin'=>'1','campaign_select'=>'1'])).'">Select matches for a critical campaign</a></p>';
        if(($_GET['campaign_select']??'')==='1'){
            try{
                $planner=new Planner($registry,GreenConfig::core());$catalog=$planner->catalogue(time());
                echo '<h3>New critical campaign</h3><p>Choose up to ten matches starting within seven days. Only members opting into critical calls and competitively relevant to the selected matches can qualify.</p>';
                self::startForm($csrf,$adminCsrf,['kind'=>'critical']);
                echo '<div class="scroll"><table><thead><tr><th>Match</th><th>Start (UTC)</th><th>Category</th></tr></thead><tbody>';
                foreach($catalog['matches'] as $m)echo '<tr><td><label class="choice"><input type="checkbox" name="matches[]" value="'.\h($m['matchId']).'"> '.\h($m['name']).'</label></td><td>'.\h(self::time((int)$m['startTime'])).'</td><td>'.\h($m['category']).'</td></tr>';
                echo '</tbody></table></div><label>Optional administrator message (plain text, maximum 1000 bytes)<textarea name="campaign_message" rows="3" maxlength="1000"></textarea></label><button name="action" value="plan_start">Build critical audience preview</button></form>';
            }catch(\Throwable){echo '<p>Green match catalogue unavailable. No campaign was created.</p>';}
        }
        echo '<h3>Recent planning runs</h3><div class="scroll"><table><thead><tr><th>Run</th><th>State</th><th>Checked</th><th>Updated (UTC)</th></tr></thead><tbody>';
        foreach($ledger->recent() as $run){
            echo '<tr><td><a href="'.\h(\url(['pra_admin'=>'1','plan_run'=>$run['id']])).'">#'.\h($run['id']).' · '.\h(self::kind($run['kind'])).'</a></td><td>'.\h(self::status($run['status'])).'</td><td>'.\h($run['checked']).'</td><td>'.\h(self::time((int)$run['updated'])).'</td></tr>';
        }
        echo '</tbody></table></div>';
        if($selected){
            try{$run=$ledger->run($selected);}catch(\InvalidArgumentException){echo '<p>Planning run unavailable.</p></section>';return;}
            $counts=$ledger->counts($selected);
            echo '<h3>Run #'.\h($selected).' · '.\h(self::kind($run['kind'])).'</h3><p><strong>'.\h(self::status($run['status'])).'</strong> · Created by '.\h($run['actor']).' · '.\h(self::time((int)$run['created'])).'</p>';
            if($run['selection'])echo '<p>Selected match IDs: '.\h(implode(', ',$run['selection'])).'</p>';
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
            $after=max(0,(int)($_GET['plan_after']??0));$rows=$ledger->plans($selected,$after,50);
            echo '<h4>Recipient plans and previews</h4><div class="scroll"><table><thead><tr><th>Username</th><th>State</th><th>Due / preview time</th><th>Matches and reasons</th></tr></thead><tbody>';
            foreach($rows as $row){
                echo '<tr><td>'.\h($row['username']).'</td><td>'.\h(self::status($row['status'])).'<br><small>'.\h($row['reason']).'</small></td><td>'.\h(self::time((int)$row['due'])).'<br>'.\h($row['slot']??'').'</td><td>';
                foreach($row['matches'] as $m)echo '<p><a href="'.\h($m['url']).'">'.\h($m['name']).'</a><br>'.\h($m['localTime']).'<br><small>'.\h($m['reason']).'</small></p>';
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
            if(count($rows)===50)echo '<p><a href="'.\h(\url(['pra_admin'=>'1','plan_run'=>$selected,'plan_after'=>end($rows)['id']])).'">Next recipient plans</a></p>';
            if($after>0)echo '<p><a href="'.\h(\url(['pra_admin'=>'1','plan_run'=>$selected])).'">First recipient plans</a></p>';
            echo '<details><summary>Planning history</summary>';
            foreach($ledger->events($selected) as $e)echo '<p>'.\h(self::time((int)$e['at'])).' · '.\h($e['actor']).' · '.\h(str_replace('_',' ',$e['kind'])).'</p>';
            echo '</details>';
        }
        echo '</section>';
    }
}
