#!/usr/bin/env python3
"""Real candidate routing / assistant engine and public/embedded guides using Chromium."""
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
        proof=ROOT/'c217-proofs';proof.mkdir(exist_ok=True)
        with sync_playwright() as pw:
            exe=os.environ.get('CHROMIUM') or shutil.which('chromium') or shutil.which('google-chrome')
            browser=pw.chromium.launch(executable_path=exe,headless=True,args=['--no-sandbox'])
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
                # Actual new alias, explicit query retained; no accidental nested network paths.
                assert page.goto(origin+'/matchassistant?sample=1').status==200
                page.wait_for_function('window.P2K_ASSISTANT_ENTRY?.path === "/matchassistant/"')
                assert page.url==origin+'/matchassistant/?sample=1'
                assert page.evaluate('document.baseURI')==origin+'/'
                expect(page.locator('#p2kSearchButton')).to_be_visible()
                if mode=='member':
                    expect(page.locator('.p2k-auth-assistant-user')).to_be_visible(timeout=15000)
                    expect(page.locator('input[name=p2kMatchType][value=chess960]')).to_be_checked()
                else:
                    expect(page.locator('#p2kUsername')).to_be_visible();page.locator('#p2kUsername').fill(user)
                # Compare the real legacy and new assistant DOM/results with same fixture on explicit search.
                page.locator('#p2kSearchButton').click()
                expect(page.locator('#p2kSearchButton')).to_have_text('Refresh matches',timeout=20000)
                expect(page.locator('#p2kStatusText')).to_contain_text('no daily matches open',timeout=10000)
                assert '/server/team-points/public/player-clubs.php' in requests and '/server/team-points/public/player-stats.php' in requests
                page.screenshot(path=str(proof/(mode+'-assistant.png')))
                if mode=='guest':
                    assert page.goto(origin+'/FindMatch.htm').status==200
                    expect(page.locator('#p2kUsername')).to_be_visible()
                    page.locator('#p2kUsername').fill(user);page.locator('#p2kSearchButton').click()
                    expect(page.locator('#p2kSearchButton')).to_have_text('Refresh matches',timeout=20000)
                    expect(page.locator('#p2kStatusText')).to_contain_text('no daily matches open')
                    assert urlparse(page.url).path=='/FindMatch.htm'
                # E1: no contextual guide links on the main tabs; member/guest guides stay in My Space.
                assert page.goto(origin+'/app/').status==200
                page.wait_for_function('document.documentElement.dataset.p2kDashboardAccess === '+('"member"' if mode=='member' else '"guest"'))
                expect(page.locator('.member-guide-links, .member-guide-link, [data-member-guide]')).to_have_count(0)
                if mode=='member':
                    for area in ('insights','hall','dashboard'):
                        page.locator(f'[data-public-page="{area}"]').click()
                        expect(page.locator(f'[data-public-page="{area}"]')).to_have_class(re.compile(r'is-active'))
                        expect(page.locator('.member-guide-links, .member-guide-link, [data-member-guide]')).to_have_count(0)
                page.locator('#dashboardMySpaceTab').click()
                if mode=='guest':
                    page.locator('#mySpaceGuest a[data-open-guide]').click()
                else:
                    page.locator('[data-my-space-subtab="guides"]').click()
                expect(page.locator('#mySpaceGuidesFrame')).to_be_visible(timeout=15000)
                assert urlparse(page.url).path=='/app/' and 'tab=guides' in page.url
                frame=page.frame_locator('#mySpaceGuidesFrame')
                expect(frame.locator('h1')).to_have_text('Guides & Resources',timeout=15000)
                frame.locator('a[href="/guides/?guide=dashboard&embed=1"]').click()
                expect(frame.locator('h1')).to_have_text('Your P2K Dashboard',timeout=15000)
                frame.locator('a[href="/guides/?guide=match-assistant&embed=1"]').first.click()
                expect(frame.locator('h1')).to_have_text('Match Assistant')
                assert len(ctx.pages)==1 and urlparse(page.url).path=='/app/'
                frame.locator('a[href="/guides/?embed=1"]').click()
                expect(frame.locator('h1')).to_have_text('Guides & Resources')
                expect(frame.locator('.guide-index-copy')).to_have_count(10)
                frame.locator('a[href="/guides/?guide=welcome&embed=1"]').click()
                expect(frame.locator('h1')).to_have_text('Welcome to Promote to King')
                frame.locator('a[href="/guides/?guide=dashboard&embed=1"]').click()
                expect(frame.locator('h1')).to_have_text('Your P2K Dashboard')
                assert len(ctx.pages)==1 and urlparse(page.url).path=='/app/'
                page.screenshot(path=str(proof/(mode+'-embedded-guides.png')))
                page.locator('#mySpaceBack').click()
                if mode=='guest':expect(page.locator('#mySpaceGuest')).to_be_visible()
                else:
                    expect(page.locator('.my-space-card')).to_have_count(4)
                    page.locator('[data-my-space-subtab="guides"]').click()
                    expect(frame.locator('h1')).to_have_text('Guides & Resources')
                # Old bookmark still works, article link uses standalone canonical route.
                page.goto(origin+'/api/guides/?guide=welcome')
                expect(page.locator('h1')).to_have_text('Welcome to Promote to King')
                page.locator('a[href="/guides/?guide=dashboard"]').click()
                expect(page.locator('h1')).to_have_text('Your P2K Dashboard')
                assert urlparse(page.url).path=='/guides/' and not 'embed=' in page.url
                assert not nested,(mode,nested)
                assert not errors,(mode,errors)
                ctx.close()
                print('PASS C actual candidate',mode,'assistant engine and public/embedded guide navigation',flush=True)
            ctx=browser.new_context(viewport={'width':390,'height':860});page=ctx.new_page()
            def mobile_route(r):
                u=urlparse(r.request.url)
                if u.netloc!=urlparse(origin).netloc:r.abort()
                elif u.path=='/server/team-points/public/oauth.php':r.fulfill(json={'ok':True,'enabled':True,'authenticated':False,'csrf':'fixture'})
                elif u.path.startswith(('/server/','/api/')):r.fulfill(content_type='text/html' if r.request.is_navigation_request() else 'application/json',body='<h1>Widget</h1>' if r.request.is_navigation_request() else '{"ok":true}')
                else:r.continue_()
            ctx.route('**/*',mobile_route)
            page.goto(origin+'/app/?page=my-space&tab=guides')
            expect(page.frame_locator('#mySpaceGuidesFrame').locator('h1')).to_have_text('Guides & Resources')
            assert page.locator('body').evaluate('(b)=>b.scrollWidth <= window.innerWidth')
            page.screenshot(path=str(proof/'mobile-guides.png'))
            page.goto(origin+'/matchassistant/index.html')
            expect(page.locator('#p2kSearchButton')).to_be_visible()
            assert page.url==origin+'/matchassistant/'
            page.screenshot(path=str(proof/'mobile-assistant.png'))
            ctx.close();browser.close()
    except Exception:
        log.seek(0);print(log.read()[-5000:],file=sys.stderr);raise
    finally:
        proc.terminate();proc.wait(timeout=10);log.close()
