<?php
declare(strict_types=1);
namespace P2K\EmailAlerts;

use PDO;
use P2K\Green\GreenConfig;
use P2K\Green\PlayerClubMemberships;
use P2K\TeamPoints\OAuthSession;
use P2K\TeamPoints\PublicReadDatabase;
require_once __DIR__.'/MessageAssets.php';
require_once __DIR__.'/MessageImages.php';

/** Dedicated read-only admin workspace. No Registry instance, planner,
 * sender, transport, subscription or unsubscribe token is used. */
final class DigestSimulator
{
    public static function defaults():array
    {
        return array_replace(Registry::defaults(),['frequency'=>'daily','timezone'=>'UTC']);
    }
    public static function generate(PDO $green,string $username,array $preferences,string $webRoot,?PDO $profiles=null,?int $now=null,?callable $acquire=null):array
    {
        $now=$now??time();
        $result=Simulation::digestForMember($green,$username,$preferences,$now);
        $acquisition='';
        if($acquire!==null&&!$result['context']['clubMembershipFresh']){
            $target=PlayerClubMemberships::target($green,$result['context']['username']);
            if($target){
                try{
                    $stamp=time();
                    $r=$acquire('https://api.chess.com/pub/player/'.rawurlencode($target['username_key']).'/clubs');
                    $status=(int)($r['status']??0);
                    $payload=is_array($r['json']??null)?$r['json']:null;
                    PlayerClubMemberships::observe($green,$target,$status,$payload,Registry::CLUB,$stamp);
                    $result=Simulation::digestForMember($green,$username,$preferences,time());
                    $acquisition=$result['context']['clubMembershipFresh']?'Club memberships refreshed in Green.':'Club membership acquisition unsuccessful (HTTP '.$status.'); eligibility remains unresolved.';
                }catch(\Throwable){$acquisition='Club membership refresh failed or is unavailable; eligibility remains unresolved.';}
            }
        }
        $message=null;
        if($result['matches']){
            $logos=MessageAssets::logos($result['matches'],$green,$profiles);
            $message=MessageImages::renderPreview($webRoot,$result['context']['preferences']['frequency'],$result['context']['username'],$result['matches'],'',$logos);
        }
        return ['result'=>$result,'message'=>$message,'elapsed_at'=>$now,'acquisition'=>$acquisition];
    }
    public static function render(string $csrf,string $adminCsrf,string $webRoot,bool $preview,bool $post):void
    {
        $p=self::defaults();$username='';$output=null;$error='';
        if($post){
            try{
                if($preview||($_POST['action']??'')!=='simulate_digest')throw new \InvalidArgumentException('Only a digest simulation is allowed here.');
                $username=is_string($_POST['username']??null)?trim($_POST['username']):'';
                $username=Registry::username($username);
                $p=Registry::preferences($_POST);
                if(!in_array($p['frequency'],['daily','weekly'],true))throw new \InvalidArgumentException('Choose a daily or weekly digest preview.');
                $green=GreenConfig::core();$profiles=null;
                try{$profiles=PublicReadDatabase::core();}catch(\Throwable){}
                $output=self::generate($green,$username,$p,$webRoot,$profiles,null,static function(string $url):array{
                    $batch=OAuthSession::batchForAuthorizedRequest([['id'=>'pra-clubs','url'=>$url]],1);
                    return $batch['results'][0]??[];
                });
            }catch(\InvalidArgumentException $e){http_response_code(400);$error=$e->getMessage();}
            catch(\Throwable){http_response_code(503);$error='Current Green data is unavailable. Retry after synchronization.';}
        }
        echo '<section id="pra-digest-simulator"><h2>Digest simulator</h2><p>Generate the recruitment email for any current P2K member, including members who have never subscribed. Uses the latest available Green data and the real digest eligibility and email rendering code.</p><p class="notice"><strong>Simulation only.</strong> No email will be sent, no subscription will be created or modified, and no delivery or planning records will be generated. Notification schedules and delivery scope do not apply here; match eligibility and freshness checks still apply.</p>';
        if($preview){echo '<p>Candidate preview — simulation requires the promoted runtime and current Green data.</p></section>';return;}
        if($error!=='')echo '<p role="alert" class="notice">'.\h($error).'</p>';
        echo '<form method="post" action="/emailalerts/?pra_admin=1&amp;tab=simulator" id="pra-simulator-form">';
        \formToken($csrf,$adminCsrf);
        echo '<div class="search"><label>Chess.com username<input name="username" type="text" required maxlength="80" autocomplete="off" value="'.\h($username).'" placeholder="Enter a member username"></label><label>Digest type<select name="frequency">';
        foreach(['daily'=>'Daily','weekly'=>'Weekly'] as $value=>$label)echo '<option value="'.$value.'"'.($p['frequency']===$value?' selected':'').'>'.$label.'</option>';
        echo '</select></label><button name="action" value="simulate_digest">Simulate digest now</button></div><details class="pra-diagnostics"><summary>Simulation preferences</summary><p class="muted">Temporary filters for this test only. Default: all matches, both variants, all time controls, UTC. No saved member preferences are read or changed.</p><div class="search"><label>Match category<select name="category">';
        foreach(['all'=>'League and friendly','league'=>'League only','friendly'=>'Friendly only'] as $v=>$label)echo '<option value="'.$v.'"'.($p['category']===$v?' selected':'').'>'.$label.'</option>';
        echo '</select></label><label>Display time zone<select name="timezone">';
        $zones=array_unique(array_merge(['UTC'],\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC)));
        foreach($zones as $zone)echo '<option value="'.\h($zone).'"'.(($p['timezone']?:'UTC')===$zone?' selected':'').'>'.\h($zone).'</option>';
        echo '</select></label></div><p><strong>Chess variants</strong></p><div class="choices">';
        foreach(['standard'=>'Standard','chess960'=>'Chess960'] as $v=>$label)\check('variants[]',$v,$label,in_array($v,$p['variants'],true));
        echo '</div><p><strong>Time controls</strong></p>';
        \check('all_times','1','All time controls',$p['all_times']);
        echo '<div class="choices">';
        foreach(Registry::CONTROLS as $days)\check('time_controls[]',(string)$days,$days.($days===1?' day per move':' days per move'),in_array($days,$p['time_controls'],true));
        echo '</div><p class="muted">Uncheck all time controls to test only the selected individual controls.</p></details></form></section>';
        if(!$output)return;
        $r=$output['result'];$ctx=$r['context'];$cnt=$r['counts'];
        echo '<section id="pra-simulator-result"><h2>Simulation result — '.\h($ctx['username']).'</h2><p class="muted">Generated '.\h(gmdate('Y-m-d H:i:s',$output['elapsed_at'])).' UTC · Daily rating '.\h($ctx['classical']?:'Unavailable').' · Chess960 '.\h($ctx['chess960']?:'Unavailable').'</p><p>'.\h($ctx['from']).' – '.\h($ctx['until']).'</p><p class="muted">Ratings checked: '.\h($ctx['ratingCheckedAt']).' · Club memberships: '.\h($ctx['clubMembershipFresh']?'Fresh':'Missing or stale').($ctx['clubMembershipCheckedAt']?' ('.\h(gmdate('Y-m-d H:i:s',$ctx['clubMembershipCheckedAt'])).' UTC)':'').'</p>';
        if($output['acquisition']!=='')echo '<p class="notice">'.\h($output['acquisition']).'</p>';
        echo '<div class="stats pra-simulation-stats">';
        foreach(['total'=>'Matches assessed','qualifying'=>'Included in digest','excluded'=>'Excluded','provisional'=>'Awaiting verification','withheld'=>'Other unresolved','refresh_overdue'=>'Refresh overdue'] as $key=>$label)echo '<div><strong>'.\h($cnt[$key]).'</strong>'.\h($label).'</div>';
        echo '</div>';
        if($output['message']){
            $msg=$output['message'];
            echo '<h3>Rendered email</h3><p><strong>Subject:</strong> '.\h($msg['subject']).'</p><p class="muted">Email body preview. Links are disabled; no recipient address or unsubscribe token is generated. Opponent logos depend on cached presentation data.</p>';
            // The real renderer escapes every dynamic field. Isolate the HTML
            // and disable navigation; no executable content or forms.
            $html=str_replace(' href=',' data-preview-href=',$msg['html']);
            echo '<iframe class="pra-simulator-email" title="Simulated recruitment email" sandbox="" referrerpolicy="no-referrer" srcdoc="'.\h($html).'"></iframe>';
            echo '<details class="pra-diagnostics"><summary>Plain-text email</summary><pre class="pra-simulator-text">'.\h($msg['text']).'</pre></details>';
        }else echo '<p class="notice"><strong>No email would be generated.</strong> '.(!$ctx['clubMembershipFresh']?'Club memberships could not be verified; recommendations are withheld.':'No matches currently qualify under these filters and freshness rules.').'</p>';
        if($r['diagnostics']){
            echo '<details class="pra-diagnostics"><summary>Eligibility diagnostics ('.\h(count($r['diagnostics'])).' matches)</summary><div class="scroll"><table><thead><tr><th>Match</th><th>State</th><th>Reasons</th><th>Match verified</th></tr></thead><tbody>';
            foreach($r['diagnostics'] as $d)echo '<tr><td><a href="'.\h($d['url']).'">'.\h($d['name']).'</a></td><td>'.\h($d['state']).'</td><td>'.\h(implode(' · ',$d['reasons'])).'</td><td>'.\h($d['lastVerifiedAt']).'</td></tr>';
            echo '</tbody></table></div></details>';
        }
        echo '</section>';
    }
}
