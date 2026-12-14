"""Focused pending 2.16.10 PDR checks; no packaging or live service calls."""
import json, os, re, shutil, subprocess, tempfile
from pathlib import Path
from html import escape
from playwright.sync_api import sync_playwright, expect

ROOT=Path(__file__).resolve().parents[1]
BASE="131c9259d02f5613223fdf9ef4f96b6bf774994b"
def read(path):return (ROOT/path).read_text()
def previous(path):return subprocess.check_output(["git","show",BASE+":"+path],cwd=ROOT,text=True)
def require(value,message):assert value,message

# Actual widget iframe styles; small isolated documents reproduce native browser
# scroll chaining without relying on live authentication or service responses.
widget_css=read("assets/css/widgets/p2k-embed-v2153.css")
spot_css=read("assets/css/widgets/p2k-spotlight-v2159.css")
def pdr_styles(source):return source.split("<?php if ($pdr): ?><style>",1)[1].split("</style>",1)[0]
embed_path="server/widgets/public/embed.php"
def scroll_fixture(source):
    html='<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{border:0;width:300px;height:340px;display:inline-block}main.fixture{padding-top:120px}footer{height:2000px}</style><main class="fixture">'
    for key in ("trophy-spotlight","club-progress","hall-of-fame","expanded"):
        expanded=key=="expanded"
        widget="hall-of-fame" if expanded else key
        content=('<div style="height:80px">Control</div><div class="p2kw-hof-list is-expanded">'+''.join(f'<div style="height:29px">Player {i}</div>' for i in range(25))+'</div><div style="height:30px">Back</div>') if expanded else '<div style="height:170px">Widget</div>'
        scoped='body[data-widget="'+widget+'"] .p2kw-content{overflow:hidden!important}' if widget!="hall-of-fame" else ""
        styles=widget_css+spot_css+pdr_styles(source)+scoped
        child=f'<!doctype html><style>{styles}</style><body data-surface="public-dashboard" data-widget="{widget}"><main class="p2kw-root"><section class="p2kw-panel"><div class="p2kw-content">{content}</div></section></main>'
        html+=f'<iframe id="{key}" srcdoc="{escape(child,quote=True)}"></iframe>'
    return html+"</main><footer></footer>"

# Use the actual recommendation rules, including their original breakpoints,
# in a minimal shared-shell fixture. Avoid unrelated page-wide style effects.
def row_css(source):
    start=source.index(".dashboard-recommendations {")
    end=source.index(".dashboard-empty {",start)
    rules=source[start:end]
    narrow="""@media (max-width:620px){
      .dashboard-recommendation{grid-template-columns:1fr auto}
      .dashboard-recommendation-line{flex-wrap:wrap;overflow:visible}
      .dashboard-recommendation-title{min-width:100%;white-space:normal}
    }
    @media (min-width:621px) and (max-width:1040px){
      .dashboard-recommendation-line{gap:5px}
      .dashboard-tag{padding-inline:5px;font-size:9px}
      .dashboard-recommendation-title{font-size:12px}
      .dashboard-recommendation-date{font-size:10px}
    }"""
    marker="/* Compact opponent artwork:"
    extra=source[source.index(marker):] if marker in source else ""
    return "*{box-sizing:border-box}body{font:13px Arial,sans-serif;margin:0}[hidden]{display:none!important}"+rules+narrow+extra

items=[dict(league=a,scoreLabel=b,score=92,ratingRange=c,rules=d,name=n,startTime=1797408000,url="https://www.chess.com/club/matches/123",opponentSlug=slug,opponentName=slug) for a,b,c,d,n,slug in [
 ("TCMAC","Highly recommended","U1800","Daily","Pantheon — 1 day per move club","op-a"),
 ("Open","Recommended","U1600","Daily","Promote to King vs Chess Friends","op-b"),
 ("1WL","Recommended","0+","Chess960","One World League — Round 12","op-c"),
 ("Open","Highly recommended","0+","Daily","Friendly match versus Club Name","op-a"),
 ("PCL","Recommended","U1500","Daily","League match","op-d")]]
setup="""window.testState={recommendationFrame:{contentWindow:{}},view:'public',assistantDedicated:true};
window.module=window.P2K_DASHBOARD_MODULES.matchAssistant.create({state:testState,byId:id=>document.getElementById(id),viewed:()=>'alpha',preservedURL:()=>new URL('https://example.com/'),config:{},renderAdminPriorityCard:()=>{},renderTeamIndicators:()=>{},setText:()=>{}});"""
assistant_path="assets/js/dashboard/match-assistant.js"
css_path="assets/css/dashboard-v2.css"

with sync_playwright() as pw:
    executable=shutil.which("google-chrome") or shutil.which("chromium")
    browser=pw.chromium.launch(headless=True,args=["--no-sandbox"],**({"executable_path":executable} if executable else {}))
    for mode,source in (("old",previous(embed_path)),("new",read(embed_path))):
        page=browser.new_page(viewport={"width":1400,"height":650})
        page.set_content(scroll_fixture(source))
        for key in ("trophy-spotlight","club-progress","hall-of-fame"):
            page.evaluate("scrollTo(0,0)")
            page.locator("#"+key).hover()
            page.mouse.wheel(0,140)
            page.wait_for_timeout(300)
            y=page.evaluate("scrollY")
            require(y==0 if mode=="old" else y>0,(mode,key,y))
        if mode=="new":
            page.evaluate("scrollTo(0,0)")
            loc=page.frame_locator("#expanded").locator(".p2kw-hof-list")
            loc.hover()
            page.mouse.wheel(0,140)
            page.wait_for_timeout(300)
            require(loc.evaluate("(e)=>e.scrollTop")>0,"expanded list did not scroll")
            require(page.evaluate("scrollY")==0,"expanded list scrolled parent")
        page.close()
    page=browser.new_page(viewport={"width":390,"height":700},is_mobile=True,has_touch=True)
    page.set_content(scroll_fixture(read(embed_path)))
    b=page.locator("#trophy-spotlight").bounding_box()
    x,y=b["x"]+b["width"]/2,b["y"]+b["height"]/2
    cdp=page.context.new_cdp_session(page)
    cdp.send("Input.dispatchTouchEvent",{"type":"touchStart","touchPoints":[{"x":x,"y":y}]})
    for i in range(1,9):
        cdp.send("Input.dispatchTouchEvent",{"type":"touchMove","touchPoints":[{"x":x,"y":y-i*18}]})
        page.wait_for_timeout(20)
    cdp.send("Input.dispatchTouchEvent",{"type":"touchEnd","touchPoints":[]})
    page.wait_for_timeout(300)
    require(page.evaluate("scrollY")>0,"touch gesture did not scroll parent")
    page.close()
    print("PASS old scroll trap reproduced; fixed native wheel/touch scroll and independent expanded Hall")

    for width in (320,390,620,768,900,1180,1452):
        heights=[]
        for mode,js,css in (("old",previous(assistant_path),previous(css_path)),("new",read(assistant_path),read(css_path))):
            page=browser.new_page(viewport={"width":width,"height":900})
            page.set_content('<style>'+row_css(css)+'</style><main style="padding:16px"><div class="dashboard-recommendations" id="recommendationsList"></div></main>')
            page.add_script_tag(content=js)
            page.evaluate(setup)
            page.evaluate('(items)=>document.getElementById("recommendationsList").replaceChildren(...items.map(module.recommendationCard))',items)
            heights.append(page.locator(".dashboard-recommendation").evaluate_all("(es)=>es.map(e=>e.getBoundingClientRect().height)"))
            if mode=="new":
                require(page.locator(".dashboard-recommendation-logo").count()==5,"five logos")
                require(page.locator(".dashboard-recommendation-line").first.evaluate("(e)=>e.firstElementChild.className")=="dashboard-recommendation-logo","logo must precede pills")
                tags=page.locator(".dashboard-tag").all_text_contents()
                require(tags[4]=="Friendly" and "Open rating" in tags and tags[0]=="TCMAC","competition/rating labels")
                require(page.evaluate("document.documentElement.scrollWidth <= innerWidth+1"),("overflow",width))
            page.close()
        require(all(after<=before+1 for before,after in zip(*heights)),(width,heights))
    print("PASS five shared recommendation rows, label distinction and unchanged/increased-free heights at 320–1452px")

    # Nonblocking cached-result path, duplicate slugs, invalid image URL and
    # a real load/error event. The actual handler and renderer are unchanged
    # outside presentation metadata; live messages share the same renderer.
    page=browser.new_page()
    page.set_content('<div id="recommendationsList"></div>')
    page.add_style_tag(content=row_css(read(css_path)))
    page.add_script_tag(content=read(assistant_path))
    page.evaluate(setup)
    page.evaluate("""()=>{const NativeURL=URL;window.URL=function(url,base){return new NativeURL(url,base==='about:blank'?'https://www.promotetoking.org/ui-v2.html':base)};window.URL.prototype=NativeURL.prototype;window.requests=[];window.fetch=async (u,o)=>{requests.push(String(u));return {ok:true,json:async()=>({ok:true,profiles:{'op-a':{icon:'https://images.chesscomfiles.com/logo.png'},'op-b':{icon:'javascript:alert(1)'},'op-c':{icon:'https://images.chesscomfiles.com/broken.png'}}})}}}""")
    page.route("https://images.chesscomfiles.com/**",lambda r:r.fulfill(status=404,body="missing") if "broken.png" in r.request.url else r.fulfill(content_type="image/svg+xml",body='<svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"><rect width="40" height="20" fill="blue"/></svg>'))
    page.evaluate('items=>module.handleRecommendationMessage({origin:location.origin,source:testState.recommendationFrame.contentWindow,data:{type:"p2k-dashboard-recommendations",username:"alpha",cached:true,recommendations:items}})',items)
    expect(page.locator('.dashboard-recommendation-logo[data-opponent-slug="op-a"] img')).to_have_count(2)
    require(page.evaluate("requests.length")==1,"one batch")
    request=page.evaluate("requests[0]")
    require("cache_only=1" in request and "op-a%2Cop-b%2Cop-c%2Cop-d" in request,request)
    expect(page.locator('.dashboard-recommendation-logo[data-opponent-slug="op-b"] img')).to_have_count(0)
    # Force a deterministic image error independently of browser network policy.
    page.locator('.dashboard-recommendation-logo[data-opponent-slug="op-a"] img').first.dispatch_event("error")
    expect(page.locator('.dashboard-recommendation-logo[data-opponent-slug="op-a"] img')).to_have_count(1)
    page.close()
    browser.close()
    print("PASS nonblocking deduplicated cache-only lookup and invalid/broken image fallback")

# Real PHP endpoint with instrumented gateway/repository fixture: no gateway,
# repair or write allowed even for stale, missing or renamed profiles.
with tempfile.TemporaryDirectory() as tmp:
    root=Path(tmp)
    (root/"public").mkdir()
    (root/"src").mkdir()
    shutil.copyfile(ROOT/"server/team-points/public/opponent-icons.php",root/"public/opponent-icons.php")
    (root/"src/bootstrap.php").write_text(r"""<?php
namespace P2K\Shared {
 class SharedChessGateway { function __construct(...$args){file_put_contents(getenv('TRAP'),'gateway');throw new \RuntimeException('Unexpected gateway');} }
}
namespace P2K\TeamPoints {
 class ApiException extends \RuntimeException {function __construct(string $m,public int $httpStatus,public string $errorCode){parent::__construct($m);}}
 class PublicReadDatabase {static function core(){return null;} static function analytics(){return null;}}
 class Repository {
  function __construct(...$args){}
  function schemaInstalled(){return true;}
  function opponentProfileSnapshots($club,$slugs){if($club!=='promote-to-king'||$slugs!==['alias','stale','missing'])throw new \RuntimeException('Bad batch');return ['alias'=>['club_url'=>'https://www.chess.com/club/canonical','display_name'=>'Canonical','icon_url'=>'https://images.chesscomfiles.com/alias.png','icon_checked_at'=>'2020-01-01 00:00:00'],'stale'=>['club_url'=>'https://www.chess.com/club/stale','display_name'=>'Stale','icon_url'=>'','icon_checked_at'=>'2020-01-01 00:00:00']];}
  static function chessClubSlugFromUrl($url){return basename(parse_url($url,PHP_URL_PATH));}
  function __call($method,$args){file_put_contents(getenv('TRAP'),$method);throw new \RuntimeException('Unexpected repository operation');}
 }
 class Http {static function method($m){if($m!=='GET')throw new \RuntimeException('Unexpected method');}static function jsonCacheable($data,$status,$ttl,$stale):never{echo json_encode(['payload'=>$data,'ttl'=>$ttl,'stale'=>$stale]);exit;}static function json($data,$status):never{echo json_encode(['payload'=>$data,'status'=>$status]);exit;}}
}
namespace {function p2k_tp_config(){return ['app'=>['club_slug'=>'promote-to-king']];}}
""")
    trap=root/"trap"
    code='$_GET=["slugs"=>"alias,stale,alias,missing","cache_only"=>"1"]; require $argv[1];'
    out=json.loads(subprocess.check_output(["php","-r",code,str(root/"public/opponent-icons.php")],env={**os.environ,"TRAP":str(trap)}))
    require(not trap.exists(),"Unexpected gateway or write/repair operation")
    require(out["payload"]["ok"] and out["ttl"]==60 and out["stale"]==300,out)
    profiles=out["payload"]["profiles"]
    require(profiles["alias"]["slug"]=="canonical" and profiles["alias"]["icon"].endswith("/alias.png") and profiles["stale"]["icon"]==profiles["missing"]["icon"]=="",out)
    print("PASS cached-only PHP endpoint: aliases, stale/missing snapshots, no gateway/repair/write")
