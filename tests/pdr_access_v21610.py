"""Visitor access: real dashboard navigation, bootstrap, PDR and v4 scripts.
Network calls are isolated fixtures, not a live authentication or database test.
"""
import json,re,shutil
from pathlib import Path
from http.server import ThreadingHTTPServer,SimpleHTTPRequestHandler
from functools import partial
from threading import Thread
from urllib.parse import urlparse,parse_qs
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
MOTTO="More than a game, more than a club."
OLD="Play together. Improve together. Promote to King."
for rel in ("index.html","ui-v2.html","config/site-branding.js","assets/js/site-config.js","assets/js/pages/site-tabs.js","assets/js/pages/dashboard-v2.js"):
    data=(ROOT/rel).read_text()
    assert MOTTO in data and OLD not in data,rel
keep=("ui-version-gate.js","site-branding.js","site-config.js","admin-session-controller.js","admin-shell.js","tool-registry.js","embedded-detail-host.js","personal-home.js","insights-controller.js","team-summary.js","match-assistant.js","match-list-dialog.js","dashboard-bootstrap.js","dashboard-v2.js")
shell=(ROOT/"ui-v2.html").read_text()
shell=re.sub(r"<script\b[^>]*>[\s\S]*?</script>",lambda m:m.group(0) if any("/"+p in m.group(0) for p in keep) else "",shell,flags=re.I)
classic=(ROOT/"index.html").read_text()
classic=re.sub(r"<script\b[^>]*>[\s\S]*?</script>",lambda m:m.group(0) if any("/"+p in m.group(0) for p in ("ui-version-gate.js","site-branding.js","site-config.js")) else "",classic,flags=re.I)
class Handler(SimpleHTTPRequestHandler):
    def log_message(self,*args):pass
server=ThreadingHTTPServer(("127.0.0.1",0),partial(Handler,directory=str(ROOT)))
Thread(target=server.serve_forever,daemon=True).start()
origin="http://127.0.0.1:"+str(server.server_port)
session_fixture="""(() => {
 let session=null;
 let ready;
 window.P2K_REAL_OAUTH_READY=new Promise(resolve=>ready=resolve);
 window.P2K_AUTH={mode:"real-oauth",enabled:true,getSession:()=>session,getDisplaySession:()=>session,getDisplayUsername:()=>session?.username||"",getCsrf:()=>"fixture"};
 window.P2K_TEAM_POINTS_CLIENT={
   connect:async()=>{throw Object.assign(Error("Not admin"),{code:"ADMIN_AUTH_FAILED"})},
   publicRequest:async()=>({ok:true,team:{},player:{available:true,points:0,match_lists:{},data_source:"green_native_core"},matches:{rows:[]}})
 };
 window.pdrResolve=(member)=>{session=member?{username:"alpha"}:null;ready(session);window.dispatchEvent(new CustomEvent("p2k-auth-change",{detail:session}));};
 window.pdrLogin=(member)=>{session=member?{username:"alpha"}:null;window.dispatchEvent(new CustomEvent("p2k-auth-change",{detail:session}));};
})();"""
try:
 with sync_playwright() as pw:
    executable=shutil.which("google-chrome") or shutil.which("chromium")
    browser=pw.chromium.launch(headless=True,args=["--no-sandbox"],**({"executable_path":executable} if executable else {}))
    def fixture(width):
        requests=[];errors=[]
        page=browser.new_page(viewport={"width":width,"height":920},reduced_motion="reduce")
        page.add_init_script(session_fixture)
        page.on("pageerror",lambda e:errors.append(str(e)))
        def route(r):
            u=urlparse(r.request.url)
            if not r.request.url.startswith(origin+"/"):
                return r.fulfill(json={"ok":True})
            q={k:v[0] for k,v in parse_qs(u.query).items()}
            if u.path in ("/","/index.html"):return r.fulfill(content_type="text/html",body=classic)
            if u.path=="/ui-v2.html":return r.fulfill(content_type="text/html",body=shell)
            if u.path in ("/server/widgets/public/embed.php","/server/events-showcase/public/embed-card.php"):
                requests.append(("widget",q.get("widget",q.get("section",""))))
                return r.fulfill(content_type="text/html",body="<p>Widget fixture</p>")
            if u.path=="/server/widgets/public/api.php":
                requests.append(("api",q.get("action")))
                if q.get("action")=="dashboard-config":return r.fulfill(json={"ok":True,"widgets":{}})
                if q.get("action")=="dashboard-layout":return r.fulfill(json={"ok":True,"username":"alpha","revision":7,"layout":[{"key":"profile","size":"3x2","x":0,"y":0},{"key":"hall-of-fame","size":"2x3","x":3,"y":0}]})
            if u.path in ("/TeamInsights.html","/Tournaments.html","/TournamentAchievementBadgesDemo.html","/FindMatch.htm"):
                requests.append(("page",u.path))
                return r.fulfill(content_type="text/html",body="<p>Page fixture</p>")
            if u.path.endswith(".php") or u.path.startswith("/api/"):return r.fulfill(json={"ok":True})
            return r.continue_()
        page.route("**/*",route)
        return page,requests,errors
    def guest(page,requests,check_url=True):
        expect(page.locator(".site-subtitle")).to_have_text(MOTTO)
        expect(page.locator('[data-public-page="hall"]')).to_be_hidden()
        expect(page.locator('[data-public-page="insights"]')).to_be_hidden()
        expect(page.locator("#hallOfFamePage")).to_be_hidden()
        expect(page.locator("#teamInsightsPage")).to_be_hidden()
        expect(page.locator(".pdr-shell[data-access=guest]")).to_be_visible()
        expect(page.locator(".pdr-frame")).to_have_count(2)
        expect(page.locator('.pdr-frame[data-pdr-widget="trophy"]')).to_be_visible()
        expect(page.locator('.pdr-frame[data-pdr-widget="progress"]')).to_be_visible()
        expect(page.locator(".dashboard-team-card")).to_be_hidden()
        expect(page.locator("#personalGuest")).to_be_visible()
        expect(page.locator("#personalMember")).to_be_hidden()
        expect(page.locator("#findMoreMatchesLink")).to_be_disabled()
        expect(page.locator(".dashboard-v3")).to_have_count(0)
        assert not any((kind=="widget" and value not in ("trophy-spotlight","club-progress")) or kind in ("api","page") for kind,value in requests),requests
        if check_url:assert parse_qs(urlparse(page.url).query).get("page")==["dashboard"],page.url
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth+1"),page.viewport_size
    for ui,width,path in (("v2",1452,"insights"),("v3",1452,"hall"),("v3",390,"team-insights"),("v4",320,"tournaments")):
        page,requests,errors=fixture(width)
        page.goto(origin+"/?ui="+ui+"&page="+path+"&name=ximoon&assistant=1")
        # No privileged tab, iframe, editor or route request before OAuth resolves.
        guest(page,requests,False)
        page.evaluate("pdrResolve(false)")
        expect(page).to_have_url(re.compile(r"[?&]page=dashboard(?:&|$)"))
        guest(page,requests)
        assert "assistant=1" not in page.url
        if ui=="v3" and width==1452:
            boxes=[page.locator(".pdr-"+key).bounding_box() for key in ("trophy","progress")]
            assert abs(boxes[0]["width"]-boxes[1]["width"])<=2,boxes
            page.evaluate("pdrLogin(true)")
            expect(page.locator('[data-public-page="hall"]')).to_be_visible()
            expect(page.locator('[data-public-page="insights"]')).to_be_enabled()
            expect(page.locator(".pdr-frame")).to_have_count(4)
            expect(page.locator("#personalMember")).to_be_visible()
            page.locator('[data-public-page="insights"]').click()
            expect(page.locator("#teamInsightsPage")).to_be_visible()
            expect(page.locator("#teamInsightsFrame")).to_have_attribute("src",re.compile("TeamInsights.html"))
            page.evaluate("pdrLogin(false)")
            expect(page).to_have_url(re.compile(r"[?&]page=dashboard(?:&|$)"))
            expect(page.locator(".pdr-frame")).to_have_count(2)
            expect(page.locator("#teamInsightsFrame")).not_to_have_attribute("src",re.compile(".+"))
            expect(page.locator('[data-public-page="hall"]')).to_be_hidden()
            expect(page.locator("#personalGuest")).to_be_visible()
            page.evaluate("history.pushState({},'', '?ui=v3&page=tournaments');window.dispatchEvent(new PopStateEvent('popstate'))")
            expect(page).to_have_url(re.compile(r"[?&]page=dashboard(?:&|$)"))
            expect(page.locator("#hallOfFamePage")).to_be_hidden()
        assert not errors,errors
        page.close()
    # Valid returning members keep a deep link while session resolution is pending.
    page,requests,errors=fixture(1452)
    page.goto(origin+"/?ui=v3&page=tournaments")
    assert parse_qs(urlparse(page.url).query)["page"]==["tournaments"],page.url
    expect(page.locator('[data-public-page="hall"]')).to_be_hidden()
    assert ("page","/Tournaments.html") not in requests
    page.evaluate("pdrResolve(true)")
    expect(page.locator("#hallOfFamePage")).to_be_visible()
    expect(page.locator("#tournamentsFrame")).to_have_attribute("src",re.compile("Tournaments.html"))
    assert not errors,errors
    page.close()
    page,requests,errors=fixture(1452)
    page.goto(origin+"/?ui=v4")
    page.evaluate("pdrResolve(true)")
    expect(page.locator("#p2k-v3-customize")).to_be_enabled()
    expect(page.locator('.v3-tile[data-widget="profile"]')).to_have_attribute("data-size","3x2")
    expect(page.locator('.v3-tile[data-widget="hall-of-fame"]')).to_have_count(1)
    expect(page.locator(".pdr-shell")).to_have_count(0)
    assert ("api","dashboard-layout") in requests
    assert not errors,errors
    page.close()
    page,requests,errors=fixture(390)
    page.goto(origin+"/?ui=v1")
    expect(page.locator(".site-subtitle")).to_have_text(MOTTO)
    page.close()
    browser.close()
    print("PASS guest-safe unresolved OAuth, v2/v3/v4 guest showcase, direct links/history, login/logout, saved v4 layout and all-view motto")
finally:
 server.shutdown()
