"""Actual PRA HTML/CSP, real parent height listener and dashboard iframe CSS.
Exercise native parent scrolling, content growth/shrink and standalone access.
Authentication and Green data are fixtures; registry is real SQLite/Sodium.
"""
import ast, os, shutil, socket, subprocess, tempfile, time, urllib.request
from pathlib import Path
from playwright.sync_api import sync_playwright
ROOT=Path(__file__).resolve().parents[1]
# Use the same isolated identity and membership fixture as the HTTP regression.
module=ast.parse((ROOT/"tests/pra_a_http_v21611.py").read_text())
bootstrap=next(ast.literal_eval(n.value) for n in module.body if isinstance(n,ast.Assign) and any(isinstance(t,ast.Name) and t.id=="bootstrap" for t in n.targets))
green_config=next(ast.literal_eval(n.value) for n in module.body if isinstance(n,ast.Assign) and any(isinstance(t,ast.Name) and t.id=="green_config" for t in n.targets))
# Browser POSTs originate from the actual isolated loopback host, not the HTTP fixture's fixed header.
bootstrap=bootstrap.replace("!=='http://fixture'","!==('http://'.($_SERVER['HTTP_HOST']??''))")
parent="""<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/assets/css/site.css">
<link rel="stylesheet" href="/assets/css/dashboard-v2.css">
<style>body{margin:0} .p2k-administration-page{width:100%;max-width:1180px;margin:auto}</style>
<main class="p2k-administration-page"><div class="dashboard-admin-detail-frame-wrap"><iframe id="adminShellDetailFrame" class="dashboard-integrated-frame dashboard-admin-detail-frame" src="/api/emailalerts/?pra_admin=1&amp;user=member00"></iframe></div></main>
<script src="/assets/js/dashboard/dashboard-bootstrap.js"></script>
<script>window.P2K_REAL_OAUTH_READY=Promise.resolve(null);P2K_DASHBOARD_MODULES.dashboardBootstrap.create(new Proxy({state:{view:"admin"},byId:id=>document.getElementById(id)||document.createElement("button")},{get:(target,key)=>target[key]||(()=>{})}));</script>"""
with tempfile.TemporaryDirectory() as tmp:
    web=Path(tmp)/"web";web.mkdir()
    for rel in ["api/emailalerts/index.php","server/emailalerts/src/Registry.php","server/emailalerts/src/SmtpCapacity.php","server/emailalerts/src/Performance.php","server/emailalerts/src/DeliveryLane.php","server/emailalerts/src/VerificationWorker.php","server/emailalerts/src/DeliveryStore.php","server/emailalerts/src/SenderStore.php","assets/js/pages/emailalerts-unsubscribe.js","server/emailalerts/src/Identity.php","server/emailalerts/src/Simulation.php","server/emailalerts/src/DigestSimulator.php","server/emailalerts/src/PlanningStore.php","server/emailalerts/src/Planner.php","server/emailalerts/src/PlanningAdmin.php","server/emailalerts/src/MessageRenderer.php","server/emailalerts/src/MessageAssets.php","server/emailalerts/src/MessageImages.php","server/emailalerts/src/MemberReason.php","server/emailalerts/src/VerificationTransport.php","assets/js/pages/emailalerts-verification.js","assets/js/pages/emailalerts-pagination.js","assets/js/shared/match-lineup-model.js","server/widgets/src/RecruitmentNeed.php","server/widgets/src/RecruitmentRadarGreenReadService.php","server/team-points-green/src/RegistrationRoster.php","server/team-points-green/src/PlayerClubMemberships.php","assets/js/pages/emailalerts-timezone.js","assets/css/emailalerts.css","assets/js/pages/emailalerts-frame.js","assets/js/pages/emailalerts-capacity.js","assets/js/pages/emailalerts-feedback.js","assets/css/site.css","assets/css/dashboard-v2.css","assets/js/dashboard/dashboard-bootstrap.js","assets/images/p2k-logo.jpg"]:
        dst=web/rel;dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/rel,dst)
    boot=web/"server/team-points/src/bootstrap.php";boot.parent.mkdir(parents=True);boot.write_text(bootstrap)
    green=web/"server/team-points-green/src/GreenConfig.php";green.parent.mkdir(parents=True,exist_ok=True);green.write_text(green_config)
    (web/"index.html").write_text(parent)
    # Exercise the actual admin shell route builder and the real OAuth URL sanitizer.
    shell_js=web/"assets/js/admin/admin-shell.js"
    shell_js.parent.mkdir(parents=True,exist_ok=True)
    shutil.copyfile(ROOT/"assets/js/admin/admin-shell.js",shell_js)
    dash=(ROOT/"assets/js/pages/dashboard-v2.js").read_text()
    start=dash.index("function applyOAuthContext(target)")
    end=dash.index("// Only a real OAuth identity",start)
    oauth_helper=dash[start:end]
    (web/"route.html").write_text("""<!doctype html><div id="adminShellDetail"><div id="adminShellDetailTabs"></div><a id="adminShellDetailStandalone"></a><div id="adminShellDetailFrameWrap"><iframe id="adminShellDetailFrame"></iframe></div><div id="adminShellNativeDetailHost"></div></div>
    <script src="/assets/js/admin/admin-shell.js"></script><script>
    const query=new URLSearchParams(location.search);
    """+oauth_helper+"""
    const state={admin:true,category:"members",adminDetail:"email-alerts",adminDetailTab:"subscribers",adminShellLoadedAt:1};
    const byId=id=>document.getElementById(id);
    const shell=P2K_DASHBOARD_MODULES.adminShell.create({state,byId,escapeHTML:s=>String(s),number:String,setText:()=>{},applyOAuthContext,setIntegratedFrameActivity:()=>{},ensureIntegratedFrame:()=>{},writeNavigationState:()=>{},tools:[]});
    shell.renderAdminShellDetail();
    </script>""")
    seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
    $s=\P2K\EmailAlerts\Registry::initialize($argv[1]);$s->setEnrollment(true,'admin');
    $p=['frequency'=>'weekly','category'=>'league','variants'=>['standard'],'all_times'=>true,'timezone'=>'Europe/Luxembourg','consent'=>'1','email'=>'sample@example.invalid','revision'=>'0'];
    for($i=0;$i<52;$i++)$s->save(sprintf('member%02d',$i),$p);
    for($i=1;$i<=12;$i++)$s->save('member00',array_replace($p,['revision'=>(string)$i,'email'=>'','frequency'=>$i%2?'daily':'weekly']));
    $s->save('@pid:101',$p,'alpha','register');
    for($i=1;$i<=23;$i++)$s->planning()->begin('digest_preview',[],'','admin',time());'''
    subprocess.check_call(["php","-r",seed,str(web)])
    with socket.socket() as sock:sock.bind(("127.0.0.1",0));port=sock.getsockname()[1]
    # Use the actual public router path helper for the alias, while retaining isolated OAuth/Green.
    router=web/"fixture-router.php"
    router.write_text("<?php define('P2K_PUBLIC_ROUTER_HELPER_ONLY',true); require "+repr(str(ROOT/"PublicRouter.php"))+"; $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH); if(in_array($path,['/emailalerts','/emailalerts/'],true)){require __DIR__.'/'.p2k_public_relative_path($path);return true;} return false;")
    proc=subprocess.Popen(["php","-S",f"127.0.0.1:{port}","-t",str(web),str(router)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,env={**os.environ,"P2K_PUBLIC_ROOT":str(web)})
    origin=f"http://127.0.0.1:{port}"
    try:
        for i in range(50):
            try:urllib.request.urlopen(origin+"/",timeout=1).close();break
            except OSError:time.sleep(.1)
        with sync_playwright() as pw:
            exe=shutil.which("google-chrome") or shutil.which("chromium")
            b=pw.chromium.launch(headless=True,args=["--no-sandbox"],**({"executable_path":exe} if exe else {}))
            route=b.new_page(extra_http_headers={"X-Fixture-User":"admin","X-Fixture-Admin":"admin"})
            route.goto(origin+"/route.html?ui=v3&admin=1&name=someoneelse")
            f=route.frame_locator("iframe")
            f.get_by_role("heading",name="Recruitment Alerts — Administration").wait_for()
            target=route.locator("iframe").get_attribute("src")
            assert "/emailalerts/" in target and "pra_admin=1" in target and "embedded=1" in target and "active=1" in target,target
            assert "&admin=1" not in target,target
            assert "pra_admin=1" in route.locator("#adminShellDetailStandalone").get_attribute("href")
            route.close()
            print("PASS real admin shell route and OAuth sanitizer preserve PRA administrative mode")
            # Real protected capacity tab with isolated SMTP configuration; no transport.
            smtp_seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
            $dir=\P2K\EmailAlerts\Registry::privateRoot($argv[1]).'/transport';mkdir($dir,0700);
            file_put_contents($dir.'/smtp.json',json_encode(['host'=>'smtp.example.invalid','port'=>465,'security'=>'tls','username'=>'sender@example.invalid','password'=>'fixture-only','from'=>'sender@example.invalid','verification_enabled'=>true]));chmod($dir.'/smtp.json',0600);'''
            subprocess.check_call(["php","-r",smtp_seed,str(web)])
            for width in (390,1366):
                cp=b.new_page(viewport={"width":width,"height":768},extra_http_headers={"X-Fixture-User":"admin","X-Fixture-Admin":"admin"})
                cp.goto(origin+"/emailalerts/?pra_admin=1&tab=capacity")
                cp.get_by_role("heading",name="Capacity & Performance").wait_for()
                cp.get_by_text("Messages accepted by SMTP — last 60 min",exact=False).wait_for()
                assert cp.locator(".pra-capacity-chart").count()==1
                assert cp.locator("meter").count()==1
                cp.get_by_text("Configure mailbox policy",exact=True).click()
                cp.get_by_label("Mailbox creation date (UTC)").fill("2020-01-01")
                assert cp.get_by_role("button",name="Save and enable policy").is_visible()
                assert cp.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
                cp.close()
            # Restore the original no-transport enrollment fixture used below.
            for cfg in Path(tmp).glob(".p2k-emailalerts-*/transport/smtp.json"):cfg.unlink()
            for transport_dir in Path(tmp).glob(".p2k-emailalerts-*/transport"):transport_dir.rmdir()
            print("PASS G3 real Capacity & Performance tab, responsive chart, counters and policy form")
            def fully_sized(page):
                page.wait_for_function("""()=>{const f=document.querySelector('iframe'),m=f?.contentDocument?.querySelector('main');return m&&f.clientHeight>=Math.ceil(m.getBoundingClientRect().height)&&f.clientHeight<=Math.max(900,Math.ceil(m.getBoundingClientRect().height)+8)}""")
            for width in (390,1180):
                page=b.new_page(viewport={"width":width,"height":680},extra_http_headers={"X-Fixture-User":"admin","X-Fixture-Admin":"admin"})
                # Reproduce the original missing height reporter.
                page.route("**/emailalerts-frame.js*",lambda route:route.abort())
                page.goto(origin+"/")
                f=page.frame_locator("iframe")
                f.get_by_role("heading",name="member00 — subscription history").wait_for()
                assert page.locator("iframe").evaluate("f=>f.clientHeight<f.contentDocument.querySelector('main').offsetHeight")
                page.unroute("**/emailalerts-frame.js*");page.reload()
                fully_sized(page)
                tall=page.locator("iframe").evaluate("f=>f.clientHeight")
                assert tall>1500
                page.mouse.move(width//2,500);page.mouse.wheel(0,900)
                page.wait_for_function("scrollY>100")
                assert page.locator("iframe").evaluate("f=>f.contentWindow.scrollY")<=1
                last=f.locator(".event").last
                last.scroll_into_view_if_needed()
                box=last.bounding_box()
                assert box and 0<=box["y"]<680,box
                # Each durable pager is independent and preserves the selected subscriber.
                registry=f.get_by_role("navigation",name="Subscriber registry pagination")
                events=f.get_by_role("navigation",name="Subscription events pagination")
                assert f.locator("#pra-subscribers tbody tr").count()==10
                assert f.locator("#pra-subscription-history .event").count()==10
                registry.get_by_role("link",name="Next",exact=True).click()
                registry.get_by_text("Showing 11–20 of 53",exact=False).wait_for()
                # Tabs render independently; returning preserves the previous registry selection/page.
                f.get_by_role("link",name="Digests",exact=True).click()
                runs=f.get_by_role("navigation",name="Recent planning runs pagination")
                runs.get_by_role("link",name="Next",exact=True).click()
                runs.get_by_text("Showing 11–20 of 23",exact=False).wait_for()
                assert f.locator("#pra-subscribers").count()==0
                f.get_by_role("link",name="Subscribers",exact=True).click()
                registry.get_by_text("Showing 11–20 of 53",exact=False).wait_for()
                f.get_by_role("heading",name="member00 — subscription history").wait_for()
                events.get_by_role("link",name="Next",exact=True).click()
                events.get_by_text("Showing 11–13 of 13",exact=False).wait_for()
                assert f.locator("#pra-subscription-history .event").count()==3
                events.get_by_role("link",name="Previous",exact=True).click()
                events.get_by_text("Showing 1–10 of 13",exact=False).wait_for()
                fully_sized(page)
                tall=page.locator("iframe").evaluate("f=>f.clientHeight")
                # Close details to exercise actual iframe shrink and growth.
                f.get_by_role("link",name="Close subscriber details").click()
                f.get_by_text("53 matching subscribers").wait_for()
                page.wait_for_function("(old)=>document.querySelector('iframe').clientHeight<old-100",arg=tall)
                fully_sized(page)
                short=page.locator("iframe").evaluate("f=>f.clientHeight")
                page.locator("iframe").evaluate("f=>f.src='/api/emailalerts/?pra_admin=1&user=member00'")
                fully_sized(page)
                page.wait_for_function("(old)=>document.querySelector('iframe').clientHeight>old+100",arg=short)
                # Reflow when viewport width changes.
                page.set_viewport_size({"width":width+110,"height":720})
                fully_sized(page)
                page.close()
                member=b.new_page(viewport={"width":width,"height":680},extra_http_headers={"X-Fixture-User":"alpha"})
                member.goto(origin+"/api/emailalerts/")
                member.get_by_role("button",name="Confirm email address").wait_for()
                assert member.get_by_role("button",name="Save subscription preferences").count()==0
                confirm=member.get_by_role("button",name="Confirm email address")
                confirm.scroll_into_view_if_needed();box=confirm.bounding_box()
                assert confirm.is_enabled() and box and 0<=box["y"] and box["y"]+box["height"]<=681
                member.get_by_role("button",name="Unsubscribe and remove email").scroll_into_view_if_needed()
                assert member.evaluate("() => document.documentElement.scrollWidth<=innerWidth+1")
                member.close()
            # Real critical workspace: search by slug, ID, category, analyzer order and persistent selections.
            picker=b.new_page(viewport={"width":1180,"height":680},extra_http_headers={"X-Fixture-User":"admin","X-Fixture-Admin":"admin","X-Fixture-Picker":"1"})
            picker.goto(origin+"/api/emailalerts/?pra_admin=1")
            picker.get_by_role("link",name="Critical alerts",exact=True).click()
            picker.get_by_role("heading",name="1. Select matches").wait_for()
            table=picker.locator('tbody[data-pra-match-picker]')
            shown=table.locator('tr:visible')
            assert shown.count()==10
            assert shown.first.locator('input').get_attribute('value')=='900'
            assert shown.nth(1).locator('input').get_attribute('value')=='901'
            assert "Indicative: 4/5 ratings known" in shown.nth(1).inner_text()
            picker.get_by_label("Search matches").fill("914")
            assert shown.count()==0
            picker.get_by_label("Show locked matches").check()
            assert shown.count()==1 and shown.first.locator('input').is_disabled()
            picker.get_by_label("Show locked matches").uncheck()
            picker.get_by_label("Search matches").fill("")
            for i in (0,1):
                row=shown.nth(i)
                expected=row.evaluate("""r=>{const d=JSON.parse(r.dataset.model),m=P2K_MATCH_LINEUP_MODEL,t=a=>({players:a.map(rating=>({rating}))});return (100*m.pairedLineup(t(d.ours),t(d.other),m.ratingBounds(d),m.maximumTeamPlayers(d)).probabilities.p2kWin).toFixed(1)+'%'}""")
                assert row.locator('[data-pra-win]').inner_text()==expected
            picker.get_by_label("Search matches").fill("philippine-test")
            assert shown.count()==1 and shown.first.locator('input').get_attribute('value')=='900'
            shown.first.locator('input').check()
            picker.locator('textarea[name=campaign_message]').fill("Keep this campaign note")
            picker.get_by_label("Search matches").fill("")
            picker.get_by_label("Category",exact=True).select_option("friendly")
            assert shown.count()==10 and shown.first.locator('input').get_attribute('value')=='901'
            picker.get_by_role("navigation",name="Critical campaign matches pagination").get_by_role("button",name="Next").click()
            assert shown.count()==3
            picker.get_by_label("Search matches").fill("913")
            assert shown.count()==1 and shown.first.locator('[data-pra-win]').inner_text()=="No opposing players"
            shown.first.locator('input').check()
            picker.get_by_label("Search matches").fill("")
            picker.get_by_label("Category",exact=True).select_option("all")
            picker.get_by_label("Sort by").select_option("win-high")
            assert shown.first.locator('input').get_attribute('value')=='901'
            picker.get_by_label("Show selected only").check()
            assert shown.count()==2
            assert set(picker.locator("form").evaluate("f=>new FormData(f).getAll('matches[]')"))=={"900","913"}
            assert picker.locator('textarea[name=campaign_message]').input_value()=="Keep this campaign note"
            picker.get_by_role("button",name="Preview eligible players").click()
            picker.locator("#pra-run-details").wait_for()
            assert "tab=critical" in picker.url and picker.locator('textarea[name=campaign_message]').count()==0
            assert picker.get_by_text("Keep this campaign note",exact=False).count()>=1
            assert picker.locator("#pra-recipient-plans").is_visible()
            assert not picker.locator("#pra-campaign-summary").evaluate("e=>e.open")
            assert all("#" not in href for href in picker.locator("#pra-tabs a").evaluate_all("aa=>aa.map(a=>a.getAttribute('href'))"))
            picker.get_by_role("link",name="Technical diagnostics & installation").click()
            picker.get_by_role("heading",name="Technical diagnostics & installation",exact=True).wait_for()
            assert picker.locator("#pra-campaign-selection").count()==0
            picker.close()
            print("PASS E2 real critical workspace tabs, slug/ID search, category, analyzer parity, unknown ordering, paging and retained selections/message")
            # Transient campaign rows retain checked values across pages, including off-page selections.
            (web/"pagination-fixture.html").write_text('<link rel="stylesheet" href="/assets/css/emailalerts.css"><form><div class="scroll"><table><tbody data-pra-paginate="Critical campaign matches">'+''.join(f'<tr><td><label><input type="checkbox" name="matches[]" value="{i}">Match {i}</label></td></tr>' for i in range(1,24))+'</tbody></table></div><textarea name="campaign_message">Keep this note</textarea></form><script defer src="/assets/js/pages/emailalerts-pagination.js"></script>')
            pag=b.new_page()
            pag.goto(origin+"/pagination-fixture.html")
            nav=pag.get_by_role("navigation",name="Critical campaign matches pagination")
            nav.get_by_text("Showing 1–10 of 23",exact=False).wait_for()
            assert pag.locator("tbody tr:visible").count()==10
            pag.get_by_label("Match 1",exact=True).check()
            nav.get_by_role("button",name="Next",exact=True).click()
            pag.get_by_label("Match 11",exact=True).check()
            nav.get_by_role("button",name="Next",exact=True).click()
            assert pag.locator("tbody tr:visible").count()==3
            pag.get_by_label("Match 23",exact=True).check()
            assert pag.locator("form").evaluate("f=>new FormData(f).getAll('matches[]')")==["1","11","23"]
            assert pag.locator("textarea").input_value()=="Keep this note"
            nav.get_by_role("button",name="Previous",exact=True).click()
            assert pag.get_by_label("Match 11",exact=True).is_checked()
            pag.close()
            # Generate synthetic SMTP-accepted tokens in the isolated private registry.
            # No real SMTP or provider interaction is performed.
            token_seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
            $s=\P2K\EmailAlerts\Registry::open($argv[1]);$now=time();
            $s->save('@pid:102',['frequency'=>'weekly','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>'UTC','consent'=>'1','email'=>'beta@example.invalid','revision'=>'0'],'beta','register');
            $tokens=[];
            foreach(['101','102'] as $id){$key='@pid:'.$id;$claim=$s->claimVerification($key,$now);$s->finishVerification($key,$claim['attempt'],true,$now);$tokens[]=$claim['token'];}
            echo json_encode($tokens);'''
            import json
            alpha_token,beta_token=json.loads(subprocess.check_output(["php","-r",token_seed,str(web)],text=True))
            wrong=b.new_page(extra_http_headers={"X-Fixture-User":"beta"})
            wrong.goto(origin+"/api/emailalerts/?verify=1#verify="+alpha_token)
            wrong.get_by_text("Invalid or expired verification code.",exact=True).wait_for()
            assert wrong.locator('button[value="confirm_verification"][data-pra-state="error"]').count()==1
            wrong.get_by_text("Status: Pending verification",exact=True).wait_for()
            wrong.close()
            # A signed-in link performs the real same-origin confirmation POST without a second click.
            member=b.new_page(extra_http_headers={"X-Fixture-User":"alpha"})
            member.goto(origin+"/emailalerts/?verify=1#verify="+alpha_token)
            member.get_by_text("Email address verified. Configure your notification preferences to qualify for recruitment delivery.",exact=True).wait_for()
            member.get_by_text("Status: Verified — configure notifications",exact=True).wait_for()
            assert alpha_token not in member.url
            for width in (390,1180):
                member.set_viewport_size({"width":width,"height":680})
                member.get_by_role("button",name="Save subscription preferences").wait_for()
                member.evaluate("scrollTo(0,0)")
                if width==390:
                    member.mouse.move(width//2,500);member.mouse.wheel(0,1600)
                    member.wait_for_function("() => window.scrollY>100")
                else:
                    assert member.evaluate("() => getComputedStyle(document.querySelector('.pra-pref-grid')).gridTemplateColumns.split(' ').length") == 2
                save=member.get_by_role("button",name="Save subscription preferences")
                save.scroll_into_view_if_needed();box=save.bounding_box()
                assert save.is_enabled() and box and 0<=box["y"] and box["y"]+box["height"]<=681
                member.get_by_role("button",name="Unsubscribe and remove email").scroll_into_view_if_needed()
                assert member.evaluate("() => document.documentElement.scrollWidth<=innerWidth+1")
            # Delayed real POST: pressed state is immediate, submitter value is
            # preserved and repeated submission is blocked before the response.
            requests=[]
            def delay_save(route):
                if route.request.method=="POST":
                    requests.append(route.request.post_data)
                    import time
                    time.sleep(.6)
                route.continue_()
            member.route("**/emailalerts/",delay_save)
            member.get_by_role("button",name="Save subscription preferences").click(no_wait_after=True)
            member.locator('button[role="switch"][aria-checked="true"]').wait_for()
            member.unroute("**/emailalerts/",delay_save)
            assert len(requests)==1 and "action=save" in requests[0]
            saved=member.locator('button[data-pra-state="success"][value="save"]')
            assert saved.inner_text()=="✓ Saved"
            assert saved.evaluate("b=>b.parentElement.querySelector('[data-pra-result=success]').textContent")== "Preferences saved. Your address remains verified."
            assert member.locator('[data-pra-result=success]').evaluate("e=>{const r=e.getBoundingClientRect();return r.top>=0&&r.bottom<=innerHeight+1}")
            member.locator('input[name="frequency"][value="weekly"]').check()
            # If already weekly, choose daily to exercise the edit transition.
            if saved.count():member.locator('input[name="frequency"][value="daily"]').check()
            assert member.locator('button[value="save"]').inner_text()=="Save subscription preferences"
            assert not member.locator('[data-pra-result=success]').is_visible()
            print("PASS G3 public response-local saved state, real action payload, viewport visibility and reset on edit")
            member.goto(origin+"/emailalerts/")
            for width,height in ((1920,1080),(1366,768),(390,680)):
                member.set_viewport_size({"width":width,"height":height})
                member.get_by_role("button",name="Save subscription preferences").wait_for()
                member.evaluate("scrollTo(0,0)")
                dims=member.evaluate("() => ({height:document.documentElement.scrollHeight,width:document.documentElement.scrollWidth,cols:getComputedStyle(document.querySelector('.pra-pref-grid')).gridTemplateColumns.split(' ').length})")
                assert dims["width"]<=width+1,dims
                if width>=1366:
                    print("G2 desktop geometry:",member.evaluate("() => Array.from(document.querySelectorAll('main, main>header, main>h1, main>p, main>form, .pra-preferences, .pra-pref-grid, .pra-pref-column, .pra-preference-actions, main>details, main>section')).map(x=>[x.tagName,x.className,Math.round(x.getBoundingClientRect().height)])"),flush=True)
                if width>=1366:
                    assert dims["cols"]==2 and dims["height"]<=height+2,(width,height,dims)
                    assert member.get_by_role("button",name="Save subscription preferences").is_visible()
                    assert member.get_by_role("button",name="Unsubscribe and remove email").is_visible()
                else:
                    assert dims["cols"]==1,dims
                    member.get_by_role("button",name="Unsubscribe and remove email").scroll_into_view_if_needed()
                print(f"PASS G2 member viewport {width}x{height}: document {dims['width']}x{dims['height']}, columns={dims['cols']}")
            # Approved single time-zone control, all season abbreviations, exact offsets and native persistence.
            combo=member.get_by_role("combobox",name="Preferred time zone")
            combo.click()
            combo.fill("+9")
            member.locator('#praTimezoneResults [role="option"]').first.wait_for()
            options=member.locator('#praTimezoneResults [role="option"]').all_text_contents()
            assert any("Asia/Tokyo" in t for t in options) and any("Asia/Seoul" in t for t in options) and all("UTC+09:00" in t for t in options),options
            combo.fill("France")
            assert any("Europe/Paris" in t for t in member.locator('#praTimezoneResults [role="option"]').all_text_contents())
            combo.fill("CEST")
            assert any("Europe/Luxembourg" in t for t in member.locator('#praTimezoneResults [role="option"]').all_text_contents())
            combo.fill("+5:45")
            assert any("Asia/Kathmandu" in t for t in member.locator('#praTimezoneResults [role="option"]').all_text_contents())
            combo.fill("Japan")
            member.locator('#praTimezoneResults [role="option"]').filter(has_text="Asia/Tokyo").click()
            assert member.locator('#praTimezone').input_value()=="Asia/Tokyo"
            assert member.locator("#praAdvancedSchedule").evaluate("e=>!e.open")
            member.locator("#praAdvancedSchedule summary").click()
            member.locator('input[name="digest_days[]"][value="3"]').check()
            member.locator("#praDigestHour").select_option("9")
            assert member.locator('input[name="frequency"][value="custom"]').is_checked()
            assert member.locator("#praTimeControls").evaluate("e=>!e.open")
            member.locator('input[name="all_times"]').uncheck()
            assert member.locator("#praTimeControls").evaluate("e=>e.open")
            member.locator('input[name="time_controls[]"][value="14"]').uncheck()
            member.get_by_role("button",name="Save subscription preferences").click()
            member.get_by_text("Preferences saved. Your address remains verified.",exact=True).wait_for()
            assert member.locator('#praTimezone').input_value()=="Asia/Tokyo"
            assert member.locator('input[name="frequency"][value="custom"]').is_checked()
            assert member.locator("#praDigestHour").input_value()=="9"
            assert not member.locator('input[name="time_controls[]"][value="14"]').is_checked()
            member.locator('button[role="switch"][aria-checked="true"]').click()
            member.locator('button[role="switch"][aria-checked="false"]').wait_for()
            assert member.locator('[data-pra-result=success]').is_visible()
            assert member.locator('[data-pra-member-due]').count()==0
            member.locator('button[role="switch"][aria-checked="false"]').click()
            member.locator('button[role="switch"][aria-checked="true"]').wait_for()
            assert member.locator('#praTimezone').input_value()=="Asia/Tokyo" and member.locator('input[name="frequency"][value="custom"]').is_checked()
            assert member.locator('[data-pra-member-due]').count()==1
            assert "09:00 JST" in member.locator('[data-pra-member-due]').inner_text()
            assert member.get_by_text("Status: Active",exact=True).count()==0
            assert member.get_by_text("Your account is included in the currently enabled recruitment delivery scope.",exact=False).count()==0
            headers={"X-Fixture-User":"admin","X-Fixture-Admin":"admin"}
            values=[]
            for zone in ("Europe/Luxembourg","America/Chicago"):
                viewer=b.new_page(timezone_id=zone,extra_http_headers=headers)
                viewer.goto(origin+"/emailalerts/?pra_admin=1&tab=digests")
                viewer.wait_for_function("(zone)=>document.querySelector('[data-pra-viewer-zone]').textContent.includes(zone)",arg=zone)
                row=viewer.locator('#pra-digest-schedule tr').filter(has_text="alpha")
                t=row.locator('time[data-pra-viewer-time]')
                assert t.count()==1
                stamp=t.get_attribute("datetime")
                actual=t.inner_text()
                expected=t.evaluate("e=>new Intl.DateTimeFormat(undefined,{weekday:'short',year:'numeric',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit',hourCycle:'h23',timeZoneName:'short'}).format(new Date(e.dateTime))")
                assert actual==expected
                values.append((stamp,actual))
                viewer.close()
            assert values[0][0]==values[1][0] and values[0][1]!=values[1][1]
            print("PASS G3.2 real toggle and member-local vs browser-local digest due instants")
            print("PASS G3.1 offset, country and seasonal abbreviation searches, custom schedule, selected controls and member pause/resume")
            member.goto(origin+"/api/emailalerts/?verify=1#verify="+alpha_token)
            member.get_by_text("This link cannot be used with the current account",exact=False).wait_for()
            member.locator('button[role="switch"][aria-checked="true"]').wait_for()
            member.close()
            # Anonymous GET/link scanning cannot confirm; explicit login carries the fragment in this tab only.
            guest=b.new_page()
            guest.goto(origin+"/api/emailalerts/?verify=1#verify="+beta_token)
            guest.get_by_role("link",name="Sign in with Chess.com").wait_for()
            assert guest.evaluate("sessionStorage.getItem('p2k.pra.verify.v1')") is None
            login=guest.get_by_role("link",name="Sign in with Chess.com")
            assert beta_token not in login.get_attribute("href") and "verify%3D1" in login.get_attribute("href")
            guest.route("**/server/team-points/public/oauth.php?*",lambda r:r.fulfill(status=200,body="Fixture OAuth",content_type="text/html"))
            login.click()
            assert beta_token not in guest.url
            guest.set_extra_http_headers({"X-Fixture-User":"beta"})
            guest.goto(origin+"/emailalerts/?verify=1&oauth_result=success")
            guest.get_by_text("Email address verified. Configure your notification preferences to qualify for recruitment delivery.",exact=True).wait_for()
            guest.get_by_text("Status: Verified — configure notifications",exact=True).wait_for()
            guest.get_by_role("button",name="Save subscription preferences").wait_for()
            assert guest.evaluate("sessionStorage.getItem('p2k.pra.verify.v1')") is None
            guest.close()
            # Anonymous link is a scanner-safe landing page; no automatic withdrawal.
            link_seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
            $s=\P2K\EmailAlerts\Registry::open($argv[1]);echo $s->unsubscribeLink('@pid:101',$s->own('@pid:101')['revision']);'''
            link=subprocess.check_output(["php","-r",link_seed,str(web)],text=True)
            unsubscribe=b.new_page(extra_http_headers={"X-Fixture-Green-Down":"1"})
            assert link.startswith("https://www.promotetoking.org/emailalerts/?unsubscribe=1#unsubscribe=")
            # Old unsubscribe email remains operational, canonical POST submits the same token.
            unsubscribe.goto(origin+"/api/emailalerts/?unsubscribe=1#unsubscribe="+link[-64:])
            unsubscribe.get_by_role("button",name="Confirm unsubscribe").wait_for()
            unsubscribe.wait_for_function("() => document.querySelector('#praUnsubscribeCode').value.length===64 && !location.hash")
            check=b.new_page(extra_http_headers={"X-Fixture-User":"alpha"})
            check.goto(origin+"/api/emailalerts/")
            check.locator('button[role="switch"][aria-checked="true"]').wait_for()
            check.close()
            unsubscribe.get_by_role("button",name="Confirm unsubscribe").click()
            unsubscribe.get_by_text("You have unsubscribed. Your stored email address has been removed.",exact=True).wait_for()
            assert unsubscribe.locator('[data-pra-result=success]').count()==1 and unsubscribe.get_by_text("✓ Unsubscribed",exact=True).is_visible()
            assert link[-64:] not in unsubscribe.url
            unsubscribe.close()
            print("PASS E2 anonymous scanner-safe unsubscribe landing, fragment clearing and explicit browser POST without OAuth or Green")
            b.close()
            print("PASS E2 real browser independent 10-entry pages, cross-page campaign selection, same-origin automatic verification, wrong identity, replay and same-tab OAuth return fixture")
        print("PASS original PRA frame clipping reproduced, native parent wheel scroll, full registry/history, pagination shrink/growth, width reflow and standalone member controls at mobile/desktop widths")
    finally:proc.terminate();proc.wait(timeout=10)
