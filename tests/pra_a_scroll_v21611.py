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
parent="""<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/assets/css/site.css">
<link rel="stylesheet" href="/assets/css/dashboard-v2.css">
<style>body{margin:0} .p2k-administration-page{width:100%;max-width:1180px;margin:auto}</style>
<main class="p2k-administration-page"><div class="dashboard-admin-detail-frame-wrap"><iframe id="adminShellDetailFrame" class="dashboard-integrated-frame dashboard-admin-detail-frame" src="/api/emailalerts/?pra_admin=1&amp;user=member00"></iframe></div></main>
<script src="/assets/js/dashboard/dashboard-bootstrap.js"></script>
<script>window.P2K_REAL_OAUTH_READY=Promise.resolve(null);P2K_DASHBOARD_MODULES.dashboardBootstrap.create(new Proxy({state:{view:"admin"},byId:id=>document.getElementById(id)||document.createElement("button")},{get:(target,key)=>target[key]||(()=>{})}));</script>"""
with tempfile.TemporaryDirectory() as tmp:
    web=Path(tmp)/"web";web.mkdir()
    for rel in ["api/emailalerts/index.php","server/emailalerts/src/Registry.php","server/emailalerts/src/Identity.php","server/emailalerts/src/Simulation.php","server/emailalerts/src/PlanningStore.php","server/emailalerts/src/Planner.php","server/emailalerts/src/PlanningAdmin.php","server/emailalerts/src/MessageRenderer.php","server/emailalerts/src/MemberReason.php","server/emailalerts/src/VerificationTransport.php","assets/js/pages/emailalerts-verification.js","server/widgets/src/RecruitmentNeed.php","server/widgets/src/RecruitmentRadarGreenReadService.php","server/team-points-green/src/RegistrationRoster.php","assets/js/pages/emailalerts-timezone.js","assets/css/emailalerts.css","assets/js/pages/emailalerts-frame.js","assets/css/site.css","assets/css/dashboard-v2.css","assets/js/dashboard/dashboard-bootstrap.js","assets/images/p2k-logo.jpg"]:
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
    for($i=1;$i<=5;$i++)$s->save('member00',array_replace($p,['revision'=>(string)$i,'email'=>'','frequency'=>$i%2?'daily':'weekly']));
    $s->save('alpha',$p);'''
    subprocess.check_call(["php","-r",seed,str(web)])
    with socket.socket() as sock:sock.bind(("127.0.0.1",0));port=sock.getsockname()[1]
    proc=subprocess.Popen(["php","-S",f"127.0.0.1:{port}","-t",str(web)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,env={**os.environ,"P2K_PUBLIC_ROOT":str(web)})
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
            assert "pra_admin=1" in target and "embedded=1" in target and "active=1" in target,target
            assert "&admin=1" not in target,target
            assert "pra_admin=1" in route.locator("#adminShellDetailStandalone").get_attribute("href")
            route.close()
            print("PASS real admin shell route and OAuth sanitizer preserve PRA administrative mode")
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
                # A shorter page must shrink, rather than preserve the old height.
                f.get_by_role("link",name="Next",exact=True).click()
                f.get_by_text("53 matching subscribers").wait_for()
                page.wait_for_function("(old)=>document.querySelector('iframe').clientHeight<old/2",arg=tall)
                fully_sized(page)
                page.locator("iframe").evaluate("f=>f.src='/api/emailalerts/?pra_admin=1&user=member00'")
                fully_sized(page)
                page.wait_for_function("(old)=>document.querySelector('iframe').clientHeight>old/2",arg=tall)
                # Reflow when viewport width changes.
                page.set_viewport_size({"width":width+110,"height":720})
                fully_sized(page)
                page.close()
                member=b.new_page(viewport={"width":width,"height":680},extra_http_headers={"X-Fixture-User":"alpha"})
                member.goto(origin+"/api/emailalerts/")
                member.get_by_role("button",name="Save subscription preferences").wait_for()
                member.mouse.move(width//2,500);member.mouse.wheel(0,1600)
                member.wait_for_function("() => window.scrollY>100")
                save=member.get_by_role("button",name="Save subscription preferences")
                save.scroll_into_view_if_needed();box=save.bounding_box()
                assert save.is_enabled() and box and 0<=box["y"] and box["y"]+box["height"]<=681
                member.get_by_role("button",name="Unsubscribe and remove email").scroll_into_view_if_needed()
                assert member.evaluate("() => document.documentElement.scrollWidth<=innerWidth+1")
                member.close()
            b.close()
        print("PASS original PRA frame clipping reproduced, native parent wheel scroll, full registry/history, pagination shrink/growth, width reflow and standalone member controls at mobile/desktop widths")
    finally:proc.terminate();proc.wait(timeout=10)
