#!/usr/bin/env python3
"""Real candidate guide iframe geometry and navigation using Chromium."""
import json,os,re,shutil,socket,subprocess,sys,tempfile,time,urllib.request,zipfile
from pathlib import Path
from urllib.parse import urlparse,parse_qs
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
def write(path,data):path.parent.mkdir(parents=True,exist_ok=True);path.write_bytes(data)
with tempfile.TemporaryDirectory() as work:
    app=Path(work)/'site';app.mkdir()
    for name in ('assets','config','server/release-control/src','server/team-points/src'):
        shutil.copytree(ROOT/name,app/name)
    with zipfile.ZipFile(sys.argv[1]) as z:
        prefix,=[p.removesuffix('CANDIDATE_RELEASE.json')+'payload/' for p in z.namelist() if p.endswith('/CANDIDATE_RELEASE.json')]
        for p in z.namelist():
            if p.startswith(prefix) and not p.endswith('/'):write(app/p.removeprefix(prefix),z.read(p))
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}';log=(Path(work)/'php.log').open('w+')
    proc=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(app),str(app/'PublicRouter.php')],cwd=app,stdout=log,stderr=log)
    try:
        for i in range(60):
            try:
                with urllib.request.urlopen(origin+'/matchassistant/',timeout=1) as r:assert r.status==200
                break
            except OSError:time.sleep(.1)
        else:raise RuntimeError('router did not start')
        proof=ROOT/'e31217-proofs';proof.mkdir(exist_ok=True)
        with sync_playwright() as pw:
            exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
            browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'],ignore_default_args=['--hide-scrollbars'])
            for mode in ('guest','member'):
                ctx=browser.new_context(viewport={'width':1360,'height':1000})
                page=ctx.new_page();requests=[];nested=[];errors=[];user='samplepromoter'
                def route(r):
                    u=urlparse(r.request.url);p=u.path;q=parse_qs(u.query)
                    if u.netloc!=urlparse(origin).netloc:
                        if u.hostname=='api.chess.com':
                            payload={'registered':[],'in_progress':[],'finished':[]} if p.endswith('/matches') else {'username':user,'url':'https://www.chess.com/member/'+user}
                            r.fulfill(json=payload,headers={'Access-Control-Allow-Origin':'*'})
                        else:r.abort()
                        return
                    requests.append(p)
                    if (p.startswith('/app/') and p not in ('/app/','/app/index.html')) or (p.startswith('/matchassistant/') and p not in ('/matchassistant/','/matchassistant/index.html')):
                        nested.append(p);r.abort();return
                    if p=='/server/team-points/public/oauth.php':
                        if q.get('action',['session'])[0]=='session':r.fulfill(json={'ok':True,'enabled':True,'authenticated':mode=='member','profile':{'username':user} if mode=='member' else None,'csrf':'fixture-csrf'})
                        elif q.get('action',[''])[0]=='batch':
                            rows=[]
                            for req in r.request.post_data_json.get('requests',[]):
                                path=urlparse(req['url']).path
                                body={'registered':[],'in_progress':[],'finished':[]} if path.endswith('/matches') else {'username':user,'url':'https://www.chess.com/member/'+user}
                                rows.append({'id':req['id'],'status':200,'body':json.dumps(body),'headers':{'Content-Type':'application/json'}})
                            r.fulfill(json={'ok':True,'results':rows})
                        else:r.fulfill(json={'ok':True})
                        return
                    if p.endswith('/player-clubs.php'):
                        r.fulfill(json={'ok':True,'fresh':True,'clubs':[{'@id':'https://api.chess.com/pub/club/promote-to-king'}]});return
                    if p.endswith('/player-stats.php'):
                        r.fulfill(json={'ok':True,'chess_daily':{'last':{'rating':1600}},'chess960_daily':{'last':{'rating':1550}}});return
                    if p.endswith('/detailed-match-analysis.php'):
                        r.fulfill(json={'allowed':False});return
                    if p=='/api/member-preferences/':
                        r.fulfill(json={'ok':True,'username':user,'revision':1,'preferences':{'timezone':'automatic','variant':'chess960','category':'league','duration':'short','eligibility':'eligible'}});return
                    if p in ('/guides','/guides/','/api/guides/','/api/guides/index.php'):
                        r.continue_();return
                    if p=='/server/team-points/public/session.php':
                        r.fulfill(status=403,json={'ok':False,'error':{'code':'ADMIN_AUTH_FAILED'}});return
                    if p.startswith('/server/') and p.endswith('.php') or p.startswith('/api/'):
                        if r.request.is_navigation_request():r.fulfill(content_type='text/html',body='<h1>Widget fixture</h1>')
                        else:r.fulfill(json={'ok':True,'rows':[],'members':[],'matches':[],'players':[],'results':[]})
                        return
                    # Other legacy tool iframes remain isolated from live data, not from route checks.
                    if r.request.is_navigation_request() and p.endswith(('.html','.htm')) and p not in ('/index.html','/ui-v2.html','/app/index.html','/matchassistant/index.html','/FindMatch.htm'):
                        r.fulfill(content_type='text/html',body='<h1>Tool fixture</h1>');return
                    r.continue_()
                ctx.route('**/*',route);page.on('pageerror',lambda e: errors.append(str(e)))
                def fit():
                    page.wait_for_function("""() => {
                      const f=document.getElementById('mySpaceGuidesFrame'),d=f.contentDocument,s=d?.querySelector('.guide-shell');
                      if(!s || !f.classList.contains('is-auto-height') || !f.clientHeight) return false;
                      if(f.getAttribute('scrolling')!=='no' || !d.documentElement.classList.contains('p2k-guide-auto-height') ||
                         d.defaultView.getComputedStyle(d.documentElement).overflowY!=='hidden' ||
                         d.documentElement.clientWidth!==d.defaultView.innerWidth) return false;
                      const h=Math.ceil(Math.max(s.getBoundingClientRect().height,s.scrollHeight))+2;
                      return Math.abs(f.clientHeight-h)<=2 && d.documentElement.scrollHeight<=f.clientHeight+1 && d.defaultView.scrollY===0;
                    }""",timeout=20000)
                    return page.locator('#mySpaceGuidesFrame').evaluate('(f)=>f.clientHeight')
                def heading_at_top():
                    page.wait_for_function("""() => {
                      const f=document.getElementById('mySpaceGuidesFrame'),h=f.contentDocument.querySelector('h1');
                      let y=f.getBoundingClientRect().top+h.getBoundingClientRect().top;
                      return y>=-3 && y<window.innerHeight*.65;
                    }""",timeout=10000)
                def index():
                    frame.locator('nav a[href="/guides/?embed=1"]').click()
                    expect(frame.locator('h1')).to_have_text('Guides & Resources')
                    fit();heading_at_top()
                def open_guide(slug,title):
                    frame.locator(f'a[href="/guides/?guide={slug}&embed=1"]').first.click()
                    expect(frame.locator('h1')).to_have_text(title,timeout=15000)
                    h=fit();heading_at_top();return h
                frame=page.frame_locator('#mySpaceGuidesFrame')
                assert page.goto(origin+'/app/?page=my-space&tab=guides').status==200
                expect(frame.locator('h1')).to_have_text('Guides & Resources')
                catalog=fit()
                assert catalog>0
                page.screenshot(path=str(proof/(mode+'-index.png')))
                long=open_guide('concept','The Promote to King Concept')
                assert long>catalog+500,(long,catalog)
                # A wheel over guide content must move the parent page, not the iframe.
                previous=page.evaluate('window.scrollY')
                bounds=page.locator('#mySpaceGuidesFrame').bounding_box()
                page.mouse.move(bounds['x']+min(160,bounds['width']/2),max(120,bounds['y']+100))
                page.mouse.wheel(0,600)
                page.wait_for_function('(prev)=>window.scrollY>prev+100',arg=previous)
                fit()
                # Real in-article table of contents: scroll the outer page to the heading.
                frame.locator('a[href="#performance-awards-and-club-tournaments"]').click()
                page.wait_for_function("""() => {
                    let f=document.getElementById('mySpaceGuidesFrame'),d=f.contentDocument;
                    let t=d.getElementById('performance-awards-and-club-tournaments');
                    let pos=f.getBoundingClientRect().top+t.getBoundingClientRect().top;
                    return d.location.hash==='#performance-awards-and-club-tournaments' && pos>=-3 && pos<innerHeight*.8;
                }""")
                fit();page.screenshot(path=str(proof/(mode+'-concept-anchor.png')))
                # From low down in a long article, open a shorter article and return to heading.
                short=open_guide('arenas-tournaments','Arenas & Internal Tournaments')
                assert short<long-500,(short,long)
                index()
                closed=open_guide('achievements','Achievements & Challenges')
                image=frame.locator('.guide-figure img').first
                image.scroll_into_view_if_needed()
                expect(image).to_have_js_property('complete',True,timeout=15000)
                page.wait_for_function("""() => document.getElementById('mySpaceGuidesFrame').contentDocument.querySelector('.guide-figure img').naturalWidth>0""")
                closed=fit()
                details=frame.locator('details.guide-achievement-family').first
                details.locator('summary').click()
                expect(details).to_have_attribute('open','')
                page.wait_for_function('(h)=>document.getElementById("mySpaceGuidesFrame").clientHeight>h+30',arg=closed)
                expanded=fit();assert expanded>closed
                details.locator('summary').click()
                page.wait_for_function('(h)=>document.getElementById("mySpaceGuidesFrame").clientHeight<h-30',arg=expanded)
                assert abs(fit()-closed)<4
                # Narrow layouts reflow text AND scale screenshots. Test actual natural height,
                # not an assumed direction of change.
                page.set_viewport_size({'width':390,'height':860})
                page.wait_for_function('()=>document.getElementById("mySpaceGuidesFrame").clientWidth<=390')
                mobile=fit();print("E3 guide heights",mode,"desktop",closed,"mobile",mobile,flush=True)
                assert page.locator('body').evaluate('(b)=>b.scrollWidth <= window.innerWidth')
                details.locator('summary').click()
                page.wait_for_function('(h)=>document.getElementById("mySpaceGuidesFrame").clientHeight>h+30',arg=mobile)
                fit();page.screenshot(path=str(proof/(mode+'-mobile-expanded.png')))
                details.locator('summary').click();fit()
                page.set_viewport_size({'width':320,'height':800});fit()
                assert page.locator('body').evaluate('(b)=>b.scrollWidth <= window.innerWidth')
                page.set_viewport_size({'width':1360,'height':1000})
                page.wait_for_function('(h)=>Math.abs(document.getElementById("mySpaceGuidesFrame").clientHeight-h)<4',arg=closed)
                fit()
                # Every real article at both desktop and mobile widths; no root gutter.
                titles={'concept':'The Promote to King Concept','welcome':'Welcome to Promote to King',
                    'dashboard':'Your P2K Dashboard','match-assistant':'Match Assistant',
                    'recruitment-alerts':'Personal Recruitment Alerts','points-ranks':'Daily & Live Team Points and Ranks',
                    'achievements':'Achievements & Challenges','team-matches':'Team Matches & Leagues',
                    'arenas-tournaments':'Arenas & Internal Tournaments','hall-profile':'Hall of Fame & Unified Player Profile'}
                for width in (1360,390):
                    page.set_viewport_size({'width':width,'height':860})
                    for slug,title in titles.items():
                        index()
                        open_guide(slug,title)
                        assert frame.locator('.guide-shell').evaluate('(s)=>s.getBoundingClientRect().bottom<=innerHeight+1')
                        # All table scrollers retain horizontal overflow; native root is the only suppression.
                        assert frame.locator('.guide-table-scroll').evaluate_all("(xs)=>xs.every(x=>['auto','scroll'].includes(getComputedStyle(x).overflowX))")
                        print('PASS E3.1',mode,width,slug,'no viewport scrollbar',flush=True)
                # A failed document retains the original scrolling fallback (no clipped content).
                page.locator('#mySpaceGuidesFrame').evaluate("(f)=>{f.src='/guides/?guide=invalid&embed=1'}")
                expect(page.locator('#mySpaceGuidesFrame')).not_to_have_class(re.compile(r'is-auto-height'))
                assert page.locator('#mySpaceGuidesFrame').evaluate("(f)=>f.style.height==='' && !f.hasAttribute('scrolling')")
                # Legacy entry and explicit deep link must fit as well.
                page.goto(origin+'/ui-v2.html?ui=v3&page=my-space&tab=guides&guide=recruitment-alerts')
                expect(frame.locator('h1')).to_have_text('Personal Recruitment Alerts')
                assert fit()>1000
                # Standalone public document stays independent; no parent auto-height treatment.
                page.goto(origin+'/guides/?guide=concept')
                expect(page.locator('h1')).to_have_text('The Promote to King Concept')
                assert page.locator('body').evaluate('(b)=>!b.classList.contains("guide-embedded") && b.scrollHeight>innerHeight')
                assert page.locator('html').evaluate("(h)=>!h.classList.contains('p2k-guide-auto-height') && getComputedStyle(h).overflowY!=='hidden'")
                page.goto(origin+'/guides/?guide=concept&embed=1')
                expect(page.locator('h1')).to_have_text('The Promote to King Concept')
                assert page.locator('html').evaluate("(h)=>!h.classList.contains('p2k-guide-auto-height') && getComputedStyle(h).overflowY!=='hidden' && h.scrollHeight>innerHeight")
                assert not nested,(mode,nested)
                assert not errors,(mode,errors)
                ctx.close()
                print('PASS E3',mode,'guide natural height, outer wheel/anchor, long to short, images, expanded details, responsive reflow and fallback',flush=True)
            browser.close()
    except Exception:
        try: print("E3 layout at failure:",page.evaluate("""() => {let f=document.getElementById("mySpaceGuidesFrame"),d=f?.contentDocument,s=d?.querySelector(".guide-shell");return {outerWidth:innerWidth,outerScroll:scrollY,frameWidth:f?.clientWidth,frameHeight:f?.clientHeight,frameClass:f?.className,childWidth:d?.documentElement?.clientWidth,childScroll:d?.defaultView?.scrollY,shellHeight:s?.getBoundingClientRect().height,docScrollHeight:d?.documentElement?.scrollHeight,href:d?.location?.href}}"""),file=sys.stderr)
        except Exception: pass
        log.seek(0);print(log.read()[-5000:],file=sys.stderr);raise
    finally:
        proc.terminate();proc.wait(timeout=10);log.close()
