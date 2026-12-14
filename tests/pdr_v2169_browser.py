"""Real PDR and parked configurable shell, actual widget templates, isolated HTTP fixtures."""
import json,re,shutil,subprocess,tempfile
from pathlib import Path
from datetime import datetime,timedelta,timezone
from http.server import ThreadingHTTPServer,SimpleHTTPRequestHandler
from functools import partial
from threading import Thread
from urllib.parse import urlparse,parse_qs
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
def php_page(path,params):
    return subprocess.check_output(["php","-r",'$_GET=json_decode($argv[1],true); require $argv[2];',json.dumps(params),str(path)],text=True)
def box(loc):
    b=loc.bounding_box()
    assert b is not None
    return b
shell=(ROOT/"ui-v2.html").read_text()
shell=re.sub(r"<script\b[^>]*>[\s\S]*?</script>",lambda m:m.group(0) if "ui-version-gate.js" in m.group(0) else "",shell,flags=re.I)
classic='<script src="/assets/js/pages/ui-version-gate.js?v=2.16.9-pdr-1"></script>'
now=datetime.now(timezone.utc)
arenas=[{"active":True,"name":f"Arena {i+1}","link":f"https://www.chess.com/tournament/live/arena/test-{i}","startAt":(now+timedelta(days=i+1)).isoformat(),"durationMinutes":180,"duration":"3h","timeControl":"3+2"} for i in range(5)]
actual=[{"date":str((now-timedelta(days=180-i)).date()),"value":380000+i*200} for i in range(181)]
settings={"enabled":True,"title":"Fixture","upperReferenceMode":"manual","upperReferencePoints":"450000","upperReferenceLabel":"Target","showPointsAxis":True,"showMonthlyAxis":True,"medalPageSize":3}
saved=[{"key":"profile","size":"3x2","x":0,"y":0},{"key":"achievements","size":"3x1","x":0,"y":2}]
class Handler(SimpleHTTPRequestHandler):
    def log_message(self,*args):pass
server=ThreadingHTTPServer(("127.0.0.1",0),partial(Handler,directory=str(ROOT)))
Thread(target=server.serve_forever,daemon=True).start()
origin="http://127.0.0.1:"+str(server.server_port)
try:
  with tempfile.TemporaryDirectory() as tmp,sync_playwright() as pw:
    temp=Path(tmp)
    # Execute exact PHP templates with an isolated filesystem and no DB bootstrap.
    for rel in ["server/widgets/public/embed.php","server/widgets/src/WidgetConfigStore.php","server/events-showcase/public/api.php","server/events-showcase/src/EventsShowcaseStore.php"]:
        dest=temp/rel;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/rel,dest)
    (temp/"api").mkdir()
    (temp/"api/_common.php").write_text('<?php function root_dir():string{return dirname(__DIR__);} function json_response(int $s,array $v):never{echo json_encode($v);exit;} function api_error(int $s,string $c,string $m):never{json_response($s,["ok"=>false,"error"=>$c]);}')
    empty=json.loads(php_page(temp/"server/events-showcase/public/api.php",{"action":"arenas"}))
    assert empty=={"ok":True,"arenas":[]} and not (temp/"data").exists(),"arena-only read must not create storage"
    executable=shutil.which("google-chrome") or shutil.which("chromium")
    browser=pw.chromium.launch(headless=True,args=["--no-sandbox"],**({"executable_path":executable} if executable else {}))
    requests=[];posts=[];errors=[]
    def route(r):
        u=urlparse(r.request.url)
        if not r.request.url.startswith(origin+"/"):
            requests.append(("external",r.request.url));return r.abort()
        q={k:v[0] for k,v in parse_qs(u.query).items()}
        action=q.get("action","")
        if u.path in ("/","/index.html"):return r.fulfill(content_type="text/html",body=classic)
        if u.path=="/ui-v2.html":return r.fulfill(content_type="text/html",body=shell)
        if u.path=="/server/events-showcase/public/embed-card.php":return r.fulfill(content_type="text/html",body=php_page(ROOT/u.path.lstrip("/"),q))
        if u.path=="/server/widgets/public/embed.php":return r.fulfill(content_type="text/html",body=php_page(temp/u.path.lstrip("/"),q))
        if u.path=="/server/events-showcase/public/api.php":
            requests.append((action,q.get("ui")))
            assert action=="arenas" and "ui" not in q
            return r.fulfill(json={"ok":True,"arenas":arenas})
        if u.path=="/server/widgets/public/api.php":
            requests.append((action,q.get("ui")))
            if action=="dashboard-config":return r.fulfill(json={"ok":True,"widgets":{}})
            if action=="dashboard-layout":
                if r.request.method=="POST":posts.append(r.request.post_data_json)
                return r.fulfill(json={"ok":True,"username":"alpha","revision":7 if r.request.method=="GET" else 8,"layout":saved})
            if action=="config":return r.fulfill(json={"ok":True,"settings":settings})
            if action=="hall-leaderboard":
                rows=[{"username":q["kind"]+"-"+str(i+1),"rank":i+1,"points":5000-i*10} for i in range(25)]
                return r.fulfill(json={"ok":True,"kind":q["kind"],"period":q.get("period","all"),"rows":rows,"pagination":{"page":1,"page_size":25,"total_rows":25,"total_pages":1}})
            if action=="tournament-highlights":
                return r.fulfill(json={"ok":True,"completed":{"name":"Fixture Cup","status":"finished","podium":{"gold":["Alpha"],"silver":["Bravo"],"bronze":["Charlie"]}},"completed_pagination":{"page":1,"pages":1,"total":1},"matches":[]})
        if u.path.endswith("team-insights.php"):return r.fulfill(json={"ok":True,"data":{"graphs":{"scoreProgression":{"actual":actual}}}})
        if "/trophy-gallery/public/api.php" in u.path:return r.fulfill(json={"ok":True,"records":[{"id":str(i),"title":"Fixture trophy "+str(i),"award_date":"2026-12-01","league":"League"} for i in range(1,5)]})
        if u.path.endswith(".php") or u.path.startswith("/api/"):return r.fulfill(json={"ok":True})
        if u.path.endswith("traffic-analytics.js"):return r.fulfill(content_type="application/javascript",body="")
        return r.continue_()
    def page_for(width):
        page=browser.new_page(viewport={"width":width,"height":920},reduced_motion="reduce")
        page.route("**/*",route)
        page.add_init_script('window.P2K_REAL_OAUTH_READY=Promise.resolve();window.P2K_AUTH={mode:"real-oauth",getSession:()=>({username:"alpha"}),getCsrf:()=>"fixture"};')
        page.on("pageerror",lambda e:errors.append(str(e)))
        return page
    page=page_for(1452)
    page.goto(origin+"/?ui=v2")
    expect(page.locator(".dashboard-team-card")).to_be_visible()
    personal=page.locator(".dashboard-personal-card").evaluate("(e)=>e.outerHTML")
    recommendations=page.locator("#recommendationsCard").evaluate("(e)=>e.outerHTML")
    assert page.locator(".pdr-shell,.dashboard-v3").count()==0
    page.goto(origin+"/?ui=v3&fixture=retained")
    expect(page.locator(".pdr-shell")).to_be_visible()
    assert "fixture=retained" in page.url
    assert page.locator(".dashboard-personal-card").evaluate("(e)=>e.outerHTML")==personal
    assert page.locator("#recommendationsCard").evaluate("(e)=>e.outerHTML")==recommendations
    expect(page.locator(".dashboard-team-card")).to_be_hidden()
    assert page.locator(".dashboard-v3").count()==0
    a,t,g,h=[box(page.locator(".pdr-"+k)) for k in ("arenas","trophy","progress","hall")]
    assert abs(a["y"]-h["y"])<2 and abs(t["y"]-g["y"])<2
    assert abs(t["y"]+t["height"]-h["y"]-h["height"])<2
    assert a["x"]<g["x"]<h["x"] and h["height"]>t["height"]
    af=page.frame_locator('[data-pdr-widget="arenas"]')
    expect(af.locator(".pc-arena-card")).to_have_count(4)
    assert abs(box(af.locator(".pc-arena-card").first)["y"]-box(af.locator(".pc-arena-card").last)["y"])<2
    tf=page.frame_locator('[data-pdr-widget="trophy"]')
    expect(tf.locator(".p2kw-trophy-meta strong")).to_have_text("Fixture trophy 1")
    tf.locator("[data-next]").click()
    expect(tf.locator(".p2kw-trophy-meta strong")).to_have_text("Fixture trophy 2")
    pf=page.frame_locator('[data-pdr-widget="progress"]')
    expect(pf.locator("svg.p2kw-progress-chart")).to_be_visible()
    hf=page.frame_locator('[data-pdr-widget="hall"]')
    expect(hf.locator("[data-username]")).to_have_count(10)
    assert hf.locator("#p2kwContent").evaluate("(e)=>e.scrollHeight<=e.clientHeight+2"),"Hall home must fit without scrolling"
    assert not any(a in ("dashboard-layout","dashboard-config") for a,b in requests)
    assert not any(a=="config" and b is not None for a,b in requests)
    page.goto(origin+"/?ui=v4")
    expect(page.locator("#p2k-v3-customize")).to_be_enabled()
    assert page.locator(".pdr-shell").count()==0
    expect(page.locator('.v3-tile[data-widget="profile"]')).to_have_attribute("data-size","3x2")
    assert page.locator(".v3-tile").count()==len(saved)
    page.locator("#p2k-v3-customize").click()
    page.locator('#p2k-v3-layout-dialog button[value="save"]').click()
    expect(page.locator("#p2k-v3-layout-dialog")).to_be_hidden()
    assert posts and posts[-1]=={"revision":7,"layout":saved},posts
    assert ("dashboard-layout","v3") in requests and ("dashboard-config","v3") in requests
    page.close()
    for width in (320,390,900,1180):
        page=page_for(width)
        page.goto(origin+"/?ui=v3")
        expect(page.locator(".pdr-shell")).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth+1"),width
        assert box(page.locator(".pdr-arenas"))["width"]>0
        if width<=390:
            expect(page.locator(".dashboard-personal-card")).to_be_visible()
            assert box(page.locator(".pdr-arenas"))["y"]>=box(page.locator(".dashboard-personal-card"))["y"]+box(page.locator(".dashboard-personal-card"))["height"]-1
            af=page.frame_locator('[data-pdr-widget="arenas"]')
            expect(af.locator(".pc-arena-card")).to_have_count(4)
            assert box(af.locator(".pc-arena-card").last)["y"]>box(af.locator(".pc-arena-card").first)["y"]
        page.close()
    assert not errors,errors
    assert not any(a=="external" and "api.chess.com" in str(b) for a,b in requests),requests
    browser.close()
    print("PASS PDR routes, unchanged personal/recommended DOM, full-height Hall, real widgets, responsive layout, arena-only source and V4 saved layout round trip")
finally:
    server.shutdown()
